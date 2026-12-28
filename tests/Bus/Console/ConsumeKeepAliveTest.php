<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Console;

use DateTimeImmutable;
use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\DriverManager;
use Middag\Framework\Bus\Attribute\Delivery;
use Middag\Framework\Bus\Console\ConsumeMessagesCommand;
use Middag\Framework\Bus\Context\FirstDispatchStamp;
use Middag\Framework\Bus\DeliveryPolicies;
use Middag\Framework\Bus\DependencyInjection\MessengerConsoleCommands;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Bus\Worker\KeepAlive;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use Middag\Framework\Tests\Bus\Worker\Fixture\ProgrammedHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;

/**
 * Work that takes long keeps its message by itself, with the real signal of the
 * system and the command as the console runs it.
 *
 * @internal
 */
#[CoversClass(KeepAlive::class)]
#[CoversClass(ConsumeMessagesCommand::class)]
#[CoversClass(MessengerConsoleCommands::class)]
#[RequiresPhpExtension('pcntl')]
final class ConsumeKeepAliveTest extends TestCase
{
    protected function setUp(): void
    {
        ProgrammedHandler::reset();

        if (!DoctrineTransportFactory::isAvailable()) {
            self::markTestSkipped((string) DoctrineTransportFactory::missingReason());
        }
    }

    protected function tearDown(): void
    {
        pcntl_alarm(0);
        ProgrammedHandler::reset();
    }

    #[Test]
    public function aLongWorkKeepsItsMessageWithoutAsking(): void
    {
        $container = $this->container();
        $seen = [];
        ProgrammedHandler::$program = static function () use ($container, &$seen): void {
            $at = static fn (): string => (string) $container->get(DbalConnection::class)->fetchOne('SELECT delivered_at FROM messenger_messages');
            $seen['taken'] = $at();
            // The alarm of the worker, brought closer: the test does not wait a minute.
            $seen['alarm'] = pcntl_alarm(2);
            self::pass(3);
            $seen['renewed'] = $at();
            $seen['next'] = pcntl_alarm(0);
        };

        $this->consume($container);

        self::assertEqualsWithDelta(KeepAlive::INTERVAL, $seen['alarm'], 2);
        self::assertGreaterThan(new DateTimeImmutable($seen['taken']), new DateTimeImmutable($seen['renewed']));
        self::assertGreaterThan(50, $seen['next'], 'there is another alarm after the first one');
        self::assertSame(0, (int) $container->get(DbalConnection::class)->fetchOne('SELECT COUNT(*) FROM messenger_messages'));
    }

    /**
     * A work with a limit of its own that does not give the signal back: the next
     * long one received the exception of it.
     */
    #[Test]
    public function aSignalThatAWorkTookIsBackForTheNextOne(): void
    {
        $container = $this->container();
        $at = static fn (): string => (string) $container->get(DbalConnection::class)->fetchOne('SELECT delivered_at FROM messenger_messages WHERE delivered_at IS NOT NULL');
        $seen = [];
        ProgrammedHandler::$program = static function () use ($at, &$seen): void {
            if (ProgrammedHandler::$calls === 1) {
                pcntl_async_signals(false);
                pcntl_signal(SIGALRM, static function (): never {
                    throw new RuntimeException('The first work took too long.');
                });
                pcntl_alarm(30);

                return;
            }

            $seen['taken'] = $at();
            $seen['alarm'] = pcntl_alarm(2);
            self::pass(3);
            $seen['renewed'] = $at();
        };
        $container->get('messenger.bus.default')->dispatch(new RecordCommand('the first'));

        $this->consume($container);

        self::assertSame(2, ProgrammedHandler::$calls, 'nothing failed, so nothing is tried again');
        self::assertEqualsWithDelta(KeepAlive::INTERVAL, $seen['alarm'], 2);
        self::assertGreaterThan(new DateTimeImmutable($seen['taken']), new DateTimeImmutable($seen['renewed']));
    }

    /**
     * The signal comes in the middle of the work, which must not receive the error.
     */
    #[Test]
    public function aRenewalThatFailsDoesNotReachTheWork(): void
    {
        $container = $this->container();
        $ended = false;
        ProgrammedHandler::$program = static function () use ($container, &$ended): void {
            $dbal = $container->get(DbalConnection::class);
            $dbal->executeStatement('ALTER TABLE messenger_messages RENAME TO away');
            pcntl_alarm(1);
            self::pass(2);
            pcntl_alarm(0);
            $dbal->executeStatement('ALTER TABLE away RENAME TO messenger_messages');
            $ended = true;
        };

        $this->consume($container);

        self::assertTrue($ended);
        self::assertSame(1, ProgrammedHandler::$calls);
    }

    #[Test]
    public function afterTheWorkThereIsNoAlarm(): void
    {
        $this->consume($this->container());

        self::assertSame(1, ProgrammedHandler::$calls);
        self::assertSame(0, pcntl_alarm(0));
    }

    #[Test]
    #[DataProvider('choices')]
    public function theOptionOfSymfonyTakesItsPlace(string $value, int $expected): void
    {
        $alarm = null;
        ProgrammedHandler::$program = static function () use (&$alarm): void {
            $alarm = pcntl_alarm(0);
        };

        $this->consume($this->container(), ['--keepalive' => $value]);

        self::assertEqualsWithDelta($expected, $alarm, 2);
    }

    /** @return iterable<string, array{string, int}> */
    public static function choices(): iterable
    {
        yield 'another interval' => ['20', 20];

        yield 'none' => ['0', 0];
    }

    /**
     * Work that hangs does not hold its message for ever.
     */
    #[Test]
    public function theMessageIsNotKeptAfterTheTotalTimeOfItsType(): void
    {
        $alarms = [];
        $keep = new KeepAlive(static function (int $seconds) use (&$alarms): void {
            $alarms[] = $seconds;
        }, new DeliveryPolicies([RecordCommand::class => new Delivery(deadlineSeconds: 3600)]));

        $keep->onReceived($this->received(time() - 3500));
        self::assertTrue($keep->goesOn());
        $keep->onEnd();

        $keep->onReceived($this->received(time() - 3601));
        self::assertFalse($keep->goesOn());

        self::assertSame([KeepAlive::INTERVAL, 0, KeepAlive::INTERVAL, 0], $alarms);
    }

    /**
     * Two messages in hand, as a handler of batches has: the alarm waits for the
     * last one.
     */
    #[Test]
    public function theAlarmStopsWithTheLastMessage(): void
    {
        $alarms = [];
        $keep = new KeepAlive(static function (int $seconds) use (&$alarms): void {
            $alarms[] = $seconds;
        });

        $keep->onReceived($this->received(time()));
        $keep->onReceived($this->received(time()));
        $keep->onEnd();
        self::assertTrue($keep->goesOn());
        self::assertSame([KeepAlive::INTERVAL], $alarms);

        $keep->onEnd();
        self::assertSame([KeepAlive::INTERVAL, 0], $alarms);
        self::assertSame([WorkerMessageReceivedEvent::class, WorkerMessageHandledEvent::class, WorkerMessageFailedEvent::class], array_keys(KeepAlive::getSubscribedEvents()));
    }

    private function received(int $firstDispatch): WorkerMessageReceivedEvent
    {
        return new WorkerMessageReceivedEvent(new Envelope(new RecordCommand('x'), [new FirstDispatchStamp($firstDispatch)]), 'async');
    }

    /**
     * Waits for the whole time: the signal ends a `sleep()` early.
     */
    private static function pass(int $seconds): void
    {
        for ($end = microtime(true) + $seconds; microtime(true) < $end;) {
            usleep(50_000);
        }
    }

    /**
     * @param array<string, string> $options
     */
    private function consume(ContainerBuilder $container, array $options = []): void
    {
        $container->get('messenger.bus.default')->dispatch(new RecordCommand('x'));
        $command = $container->get(MessengerConsoleCommands::CONSUME);
        self::assertInstanceOf(ConsumeMessagesCommand::class, $command);

        $console = new Application();
        $console->setAutoExit(false);
        $console->setCatchExceptions(false);
        $console->addCommand($command);

        self::assertSame(0, $console->run(new ArrayInput(['command' => 'messenger:consume', 'receivers' => ['async'], '--stop-when-empty' => true] + $options), new NullOutput()));
    }

    private function container(): ContainerBuilder
    {
        return BusContainer::build(
            [ProgrammedHandler::class],
            new MessengerOptions(
                transports: ['async' => new TransportOptions('doctrine://default'), 'failed' => new TransportOptions('in-memory://')],
                failureTransport: 'failed',
                routing: [RecordCommand::class => ['async']],
            ),
            static function (ContainerBuilder $container): void {
                $container->getDefinition(MessengerConsoleCommands::CONSUME)->setPublic(true);
                $container->register(DbalConnection::class, DbalConnection::class)
                    ->setFactory([DriverManager::class, 'getConnection'])
                    ->setArguments([['driver' => 'pdo_sqlite', 'memory' => true]])
                    ->setPublic(true);
            },
        );
    }
}
