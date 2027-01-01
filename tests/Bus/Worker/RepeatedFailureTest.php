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

use Closure;
use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\DriverManager;
use Middag\Framework\Bus\DependencyInjection\MessengerConsoleCommands;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Bus\Worker\FailedMessageKeeper;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use Middag\Framework\Tests\Bus\Worker\Fixture\ProgrammedHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Throwable;

/**
 * What a person repeats with `messenger:failed:retry` and fails again is still
 * in the failure transport, however many times and whatever the failure.
 *
 * @internal
 */
#[CoversClass(FailedMessageKeeper::class)]
final class RepeatedFailureTest extends TestCase
{
    private string $database;

    protected function setUp(): void
    {
        if (!DoctrineTransportFactory::isAvailable()) {
            self::markTestSkipped((string) DoctrineTransportFactory::missingReason());
        }

        $this->database = (string) tempnam(sys_get_temp_dir(), 'mfw-repeated-');
        ProgrammedHandler::reset();
    }

    protected function tearDown(): void
    {
        ProgrammedHandler::reset();
        @unlink($this->database);
    }

    /**
     * @param Closure(): Throwable $failure
     */
    #[Test]
    #[DataProvider('failures')]
    public function whatFailsAgainStaysHoweverManyTimesItIsRepeated(Closure $failure): void
    {
        ProgrammedHandler::$program = static fn (): never => throw $failure();
        $this->hasFailed('failed', 'async');

        for ($times = 1; $times <= 12; ++$times) {
            $this->repeat('failed');

            self::assertSame($times, ProgrammedHandler::$calls, 'one attempt for each time that a person asks');
        }

        $kept = $this->kept('failed');
        self::assertCount(1, $kept);
        self::assertSame('async', $kept[0]->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName());
        self::assertSame(12, RedeliveryStamp::getRetryCountFromEnvelope($kept[0]));
        self::assertLessThanOrEqual(12, \count($kept[0]->all(RedeliveryStamp::class)), 'the history does not grow for ever');
    }

    /**
     * @return iterable<string, array{Closure(): Throwable}>
     */
    public static function failures(): iterable
    {
        yield 'one that is tried again' => [static fn (): Throwable => new RuntimeException('down')];

        yield 'one that is not tried again' => [static fn (): Throwable => new UnrecoverableMessageHandlingException('refused')];
    }

    #[Test]
    public function itComesBackWithinHalfAMinuteAndNotAtOnce(): void
    {
        ProgrammedHandler::$program = static fn (): never => throw new UnrecoverableMessageHandlingException('refused');
        $this->hasFailed('failed', 'async');
        $before = time();

        $this->repeat('failed');

        $available = strtotime($this->connection()->fetchOne('SELECT available_at FROM messenger_messages') . ' UTC');
        self::assertGreaterThanOrEqual($before + 29, $available);
        self::assertLessThanOrEqual(time() + 37, $available);
    }

    #[Test]
    public function whatWorksLeavesTheFailureTransport(): void
    {
        $this->hasFailed('failed', 'async');

        $this->repeat('failed');

        self::assertSame(1, ProgrammedHandler::$calls);
        self::assertSame([], $this->kept('failed'));
    }

    #[Test]
    public function aFailureTransportThatHasItsOwnGivesTheMessageToItOnce(): void
    {
        ProgrammedHandler::$program = static fn (): never => throw new UnrecoverableMessageHandlingException('refused');
        $this->hasFailed('first', 'async');

        $this->repeat('first');

        self::assertSame([], $this->kept('first'));
        self::assertCount(1, $this->kept('failed'));
    }

    private function hasFailed(string $transport, string $origin): void
    {
        $this->container()->get('messenger.transport.' . $transport)->send(new Envelope(new RecordCommand('x'), [new SentToFailureTransportStamp($origin)]));
    }

    private function repeat(string $transport): void
    {
        [$envelope] = $this->kept($transport);
        $command = $this->container()->get(MessengerConsoleCommands::FAILED_RETRY);
        self::assertInstanceOf(Command::class, $command);

        (new CommandTester($command))->execute(
            ['id' => [$envelope->last(TransportMessageIdStamp::class)?->getId()], '--force' => true, '--transport' => $transport],
            ['interactive' => false],
        );
    }

    /**
     * @return list<Envelope> what a person sees, once the wait has passed
     */
    private function kept(string $transport): array
    {
        $this->connection()->executeStatement("UPDATE messenger_messages SET available_at = '2000-01-01 00:00:00'");
        $receiver = $this->container()->get('messenger.transport.' . $transport);
        self::assertInstanceOf(ListableReceiverInterface::class, $receiver);

        return iterator_to_array($receiver->all(), false);
    }

    private function connection(): DbalConnection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->database]);
    }

    private function container(): ContainerBuilder
    {
        return BusContainer::build(
            [ProgrammedHandler::class],
            new MessengerOptions(
                transports: [
                    'async' => new TransportOptions('doctrine://default', failureTransport: 'first'),
                    'first' => new TransportOptions('doctrine://default?queue_name=first'),
                    'failed' => new TransportOptions('doctrine://default?queue_name=failed'),
                ],
                failureTransport: 'failed',
                routing: [RecordCommand::class => ['async']],
            ),
            function (ContainerBuilder $container): void {
                $container->getDefinition(MessengerConsoleCommands::FAILED_RETRY)->setPublic(true);
                $container->register(DbalConnection::class, DbalConnection::class)
                    ->setFactory([DriverManager::class, 'getConnection'])
                    ->setArguments([['driver' => 'pdo_sqlite', 'path' => $this->database]])
                    ->setPublic(true);
            },
        );
    }
}
