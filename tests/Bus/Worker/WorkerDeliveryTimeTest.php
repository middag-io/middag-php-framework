<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Worker;

use DateTimeImmutable;
use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\DriverManager;
use InvalidArgumentException;
use Middag\Framework\Bus\Contract\DeliveryTimeInterface;
use Middag\Framework\Bus\DependencyInjection\MessengerConsoleCommands;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Transport\ClaimingConnection;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Bus\Worker\WorkerDeliveryTime;
use Middag\Framework\Bus\Worker\WorkerRunOptions;
use Middag\Framework\Bus\Worker\WorkerServices;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use Middag\Framework\Tests\Bus\Worker\Fixture\ProgrammedHandler;
use Middag\Framework\Tests\Fixture\HostQueue\ArrayLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Exception\RuntimeException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Messenger\Worker;

/**
 * A handler that asks for more time for the message it has.
 *
 * @internal
 */
#[CoversClass(ClaimingConnection::class)]
#[CoversClass(WorkerDeliveryTime::class)]
final class WorkerDeliveryTimeTest extends TestCase
{
    protected function setUp(): void
    {
        ProgrammedHandler::reset();
    }

    protected function tearDown(): void
    {
        ProgrammedHandler::reset();
    }

    #[Test]
    public function aLongHandlerKeepsItsMessageForTheTimeItAsksFor(): void
    {
        if (!DoctrineTransportFactory::isAvailable()) {
            self::markTestSkipped((string) DoctrineTransportFactory::missingReason());
        }

        $container = $this->container('doctrine://default?redeliver_timeout=600');
        $time = $container->get(DeliveryTimeInterface::class);
        $offeredAgain = [];
        $another = [];

        ProgrammedHandler::$program = static function () use ($container, $time, &$offeredAgain, &$another): void {
            $database = $container->get(DbalConnection::class);
            $wait = static fn (): int => (new DateTimeImmutable($database->fetchOne('SELECT delivered_at FROM messenger_messages') . ' UTC'))->getTimestamp() + 600 - time();

            $receiver = $container->get('messenger.transport.async');
            self::assertInstanceOf(ReceiverInterface::class, $receiver);

            foreach ([300, 7200, 60] as $seconds) {
                $time->extend($seconds);
                $offeredAgain[$seconds] = $wait();
            }

            $another = [...$receiver->get()];
        };

        $container->get('messenger.bus.default')->dispatch(new RecordCommand('x'));
        $this->work($container);

        self::assertSame(1, ProgrammedHandler::$calls);
        self::assertEqualsWithDelta(600, $offeredAgain[300], 2, 'the time of the transport, counted again from now');
        self::assertEqualsWithDelta(7200, $offeredAgain[7200], 2, 'more than the time of the transport');
        self::assertEqualsWithDelta(7200, $offeredAgain[60], 2, 'a shorter request takes nothing away');
        self::assertSame([], $another);
        self::assertSame(0, (int) $container->get(DbalConnection::class)->fetchOne('SELECT COUNT(*) FROM messenger_messages'), 'the worker still finishes its message');

        $time->extend(60);
    }

    /**
     * The command gives the worker a receiver of one message, which has no
     * keepalive: the transport that keeps the message is asked in its place.
     */
    #[Test]
    public function aRetryByTheCommandAlsoKeepsItsMessage(): void
    {
        if (!DoctrineTransportFactory::isAvailable()) {
            self::markTestSkipped((string) DoctrineTransportFactory::missingReason());
        }

        $container = $this->container('in-memory://', 'doctrine://default?redeliver_timeout=600');
        $failed = $container->get('messenger.transport.failed');
        self::assertInstanceOf(TransportInterface::class, $failed);
        $id = $failed->send(new Envelope(new RecordCommand('x'), [new SentToFailureTransportStamp('async')]))->last(TransportMessageIdStamp::class)?->getId();
        $time = $container->get(DeliveryTimeInterface::class);
        $another = null;

        ProgrammedHandler::$program = static function () use ($failed, $time, &$another): void {
            $time->extend(300);
            $another = [...$failed->get()];
        };

        $tester = new CommandTester($container->get(MessengerConsoleCommands::FAILED_RETRY));
        $tester->execute(['id' => [(string) $id], '--force' => true], ['interactive' => false]);

        self::assertSame(1, ProgrammedHandler::$calls, $tester->getDisplay());
        self::assertSame([], $another, 'a worker of the failure transport took the message that the retry runs');
        self::assertSame(0, (int) $container->get(DbalConnection::class)->fetchOne('SELECT COUNT(*) FROM messenger_messages'));
    }

    #[Test]
    public function whereNothingTakesTheMessageBackTheCallDoesNothing(): void
    {
        $container = $this->container('in-memory://');
        $time = $container->get(DeliveryTimeInterface::class);
        self::assertNotInstanceOf(KeepaliveReceiverInterface::class, $container->get('messenger.transport.async'));
        $ended = false;
        ProgrammedHandler::$program = static function () use ($time, &$ended): void {
            $time->extend(300);
            $ended = true;
        };

        $time->extend(300);
        $container->get('messenger.bus.default')->dispatch(new RecordCommand('x'));
        $this->work($container);

        self::assertTrue($ended, 'the call stopped the handler');
        self::assertSame(1, ProgrammedHandler::$calls);
        self::assertSame([], $container->get('messenger.transport.failed')->getSent());
    }

    /**
     * What `Worker::keepalive()` throws depends on the version of Symfony: for a
     * receiver with no keepalive, or for a transport that refused. The handler
     * goes on in every one.
     */
    #[Test]
    #[DataProvider('refusals')]
    public function aWorkerThatRefusesDoesNotStopTheHandler(RuntimeException $refusal, int $warnings): void
    {
        $worker = new class($refusal) extends Worker {
            public int $asked = 0;

            public function __construct(private readonly RuntimeException $refusal)
            {
                parent::__construct([], new MessageBus());
            }

            public function keepalive(?int $seconds): void
            {
                ++$this->asked;

                throw $this->refusal;
            }
        };
        $logger = new ArrayLogger();
        $time = new WorkerDeliveryTime($logger);
        $time->onStarted(new WorkerStartedEvent($worker));

        $time->extend(300);

        self::assertSame(1, $worker->asked);
        self::assertCount($warnings, $logger->messages('warning'));
    }

    /**
     * @return iterable<string, array{RuntimeException, int}>
     */
    public static function refusals(): iterable
    {
        yield 'a receiver with no keepalive has nothing to extend' => [new RuntimeException('no keepalive'), 0];

        yield 'a transport that refused is told to the log' => [new TransportException('too late'), 1];
    }

    #[Test]
    public function lessThanASecondIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new WorkerDeliveryTime())->extend(0);
    }

    private function work(ContainerBuilder $container): void
    {
        $factory = $container->get(WorkerServices::FACTORY_ID);
        $factory->run($factory->receivers('async'), new WorkerRunOptions(stopWhenIdle: true, sleepMicroseconds: 0));
    }

    private function container(string $dsn, string $failed = 'in-memory://'): ContainerBuilder
    {
        return BusContainer::build(
            [ProgrammedHandler::class],
            new MessengerOptions(
                transports: ['async' => new TransportOptions($dsn), 'failed' => new TransportOptions($failed)],
                failureTransport: 'failed',
                routing: [RecordCommand::class => ['async']],
            ),
            static function (ContainerBuilder $container): void {
                WorkerServices::register($container);
                $container->getDefinition(WorkerServices::FACTORY_ID)->setPublic(true);
                $container->getDefinition(DeliveryTimeInterface::class)->setPublic(true);
                $container->getDefinition(MessengerConsoleCommands::FAILED_RETRY)->setPublic(true);
                $container->register(DbalConnection::class, DbalConnection::class)
                    ->setFactory([DriverManager::class, 'getConnection'])
                    ->setArguments([['driver' => 'pdo_sqlite', 'memory' => true]])
                    ->setPublic(true);
            },
        );
    }
}
