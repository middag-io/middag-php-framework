<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Worker;

use Closure;
use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\DriverManager;
use Fiber;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Middleware\RejectLostDeliveryMiddleware;
use Middag\Framework\Bus\Transport\ClaimingConnection;
use Middag\Framework\Bus\Transport\ClaimingDoctrineTransport;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Bus\Worker\LostDeliveryException;
use Middag\Framework\Bus\Worker\WorkerRunOptions;
use Middag\Framework\Bus\Worker\WorkerServices;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use Middag\Framework\Tests\Bus\Worker\Fixture\ProgrammedHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;

/**
 * A message whose worker stopped in the middle of it, on `doctrine://`. The
 * table offers the message again after the `redeliver_timeout`, and the delivery
 * that was lost counts as a failed attempt, so a message that brings its worker
 * down each time ends in the failure transport.
 *
 * A worker here is a new container over the same file. It stops in a handler
 * that suspends the fiber it runs in, so the worker never gets the control back,
 * as when the process ends.
 *
 * @internal
 */
#[CoversClass(ClaimingConnection::class)]
#[CoversClass(ClaimingDoctrineTransport::class)]
#[CoversClass(RejectLostDeliveryMiddleware::class)]
#[CoversClass(LostDeliveryException::class)]
final class LostDeliveryTest extends TestCase
{
    private const int MAX_RETRIES = 2;

    private const string LONG_AGO = '2000-01-01 00:00:00';

    private string $database;

    protected function setUp(): void
    {
        if (!DoctrineTransportFactory::isAvailable()) {
            self::markTestSkipped((string) DoctrineTransportFactory::missingReason());
        }

        $this->database = (string) tempnam(sys_get_temp_dir(), 'mfw-lost-');
        ProgrammedHandler::reset();
    }

    protected function tearDown(): void
    {
        ProgrammedHandler::reset();
        @unlink($this->database);
    }

    #[Test]
    public function aMessageThatBringsItsWorkerDownEndsInTheFailureTransport(): void
    {
        ProgrammedHandler::$program = $this->theProcessEnds();
        $this->container()->get('messenger.bus.default')->dispatch(new RecordCommand('x'));

        for ($worker = 1; $worker <= 8; ++$worker) {
            $this->runWorker('async');
        }

        self::assertSame(1 + self::MAX_RETRIES, ProgrammedHandler::$calls, 'the first attempt and max_retries more');
        self::assertSame(0, $this->rows('default'), 'the message left the queue');

        $failed = $this->failedMessage();
        self::assertSame(LostDeliveryException::class, $failed->last(ErrorDetailsStamp::class)?->getExceptionClass());
        self::assertSame('async', $failed->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName());
    }

    #[Test]
    public function aMessageWhoseWorkerStoppedOnceIsHandledByTheNext(): void
    {
        $end = $this->theProcessEnds();
        ProgrammedHandler::$program = static function () use ($end): void {
            if (ProgrammedHandler::$calls === 1) {
                $end();
            }
        };
        $this->container()->get('messenger.bus.default')->dispatch(new RecordCommand('x'));

        $this->runWorker('async');
        $this->runWorker('async');

        self::assertSame(2, ProgrammedHandler::$calls);
        self::assertSame(0, $this->rows('default'));
        self::assertSame(0, $this->rows('failed'));
    }

    /**
     * The failure transport keeps a message until somebody retries or removes
     * it. Counting there would remove it: Symfony sends a message that fails in
     * its own failure transport nowhere.
     */
    #[Test]
    public function aMessageOfTheFailureTransportIsNeverLostToAWorkerThatStops(): void
    {
        ProgrammedHandler::$program = $this->theProcessEnds();
        $this->container()->get('messenger.transport.failed')->send(new Envelope(new RecordCommand('x'), [new SentToFailureTransportStamp('async')]));

        for ($worker = 1; $worker <= 6; ++$worker) {
            $this->runWorker('failed');
        }

        self::assertSame(6, ProgrammedHandler::$calls);
        self::assertSame(1, $this->rows('failed'));
    }

    private function theProcessEnds(): Closure
    {
        return static function (): void {
            Fiber::suspend();
        };
    }

    private function runWorker(string $transport): void
    {
        $factory = $this->container()->get(WorkerServices::FACTORY_ID);
        $worker = new Fiber(static fn () => $factory->run($factory->receivers($transport), new WorkerRunOptions(stopWhenIdle: true, sleepMicroseconds: 0)));
        $worker->start();
        unset($worker);

        // The redeliver_timeout passes, and the delay of a retry with it.
        $database = $this->connection();
        $database->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE delivered_at IS NOT NULL', [self::LONG_AGO]);
        $database->close();
    }

    private function rows(string $queue): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM messenger_messages WHERE queue_name = ?', [$queue]);
    }

    private function failedMessage(): Envelope
    {
        $row = $this->connection()->fetchAssociative("SELECT body, headers FROM messenger_messages WHERE queue_name = 'failed'");
        self::assertIsArray($row, 'The message is not in the failure transport.');

        return (new CommandSerializer())->decode(['body' => $row['body'], 'headers' => json_decode((string) $row['headers'], true)]);
    }

    private function connection(): DbalConnection
    {
        return DriverManager::getConnection($this->parameters());
    }

    /**
     * @return array{driver: 'pdo_sqlite', path: string}
     */
    private function parameters(): array
    {
        return ['driver' => 'pdo_sqlite', 'path' => $this->database];
    }

    private function container(): ContainerBuilder
    {
        return BusContainer::build(
            [ProgrammedHandler::class],
            new MessengerOptions(
                transports: [
                    'async' => new TransportOptions('doctrine://default', retryStrategy: ['max_retries' => self::MAX_RETRIES, 'delay' => 0]),
                    'failed' => new TransportOptions('doctrine://default?queue_name=failed'),
                ],
                failureTransport: 'failed',
                routing: [RecordCommand::class => ['async']],
            ),
            function (ContainerBuilder $container): void {
                WorkerServices::register($container);
                $container->getDefinition(WorkerServices::FACTORY_ID)->setPublic(true);
                $container->register(DbalConnection::class, DbalConnection::class)
                    ->setFactory([DriverManager::class, 'getConnection'])
                    ->setArguments([$this->parameters()])
                    ->setPublic(true);
            },
        );
    }
}
