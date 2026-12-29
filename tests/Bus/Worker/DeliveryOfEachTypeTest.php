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
use LogicException;
use Middag\Framework\Bus\Attribute\Delivery;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Context\FirstDispatchStamp;
use Middag\Framework\Bus\DeliveryPolicies;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Enum\OnLost;
use Middag\Framework\Bus\Middleware\RejectLostDeliveryMiddleware;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Bus\Worker\DeliveryDeadlineException;
use Middag\Framework\Bus\Worker\DeliveryListener;
use Middag\Framework\Bus\Worker\HeldDeliveryException;
use Middag\Framework\Bus\Worker\LostDeliveryException;
use Middag\Framework\Bus\Worker\WorkerRunOptions;
use Middag\Framework\Bus\Worker\WorkerServices;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use Middag\Framework\Tests\Bus\Worker\Fixture\ProgrammedHandler;
use Middag\Framework\Tests\Fixture\HostQueue\ArrayLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\RejectRedeliveredMessageException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;

/**
 * What a type says about its delivery, on a `doctrine://` queue: the message
 * that waits for a person, the work whose total time is over, and the notice
 * about a type that says nothing.
 *
 * A worker here is a new container over the same file, and it stops as in
 * {@see LostDeliveryTest}.
 *
 * @internal
 */
#[CoversClass(DeliveryDeadlineException::class)]
#[CoversClass(DeliveryListener::class)]
#[CoversClass(DeliveryPolicies::class)]
#[CoversClass(HeldDeliveryException::class)]
#[CoversClass(RejectLostDeliveryMiddleware::class)]
final class DeliveryOfEachTypeTest extends TestCase
{
    private const string LONG_AGO = '2000-01-01 00:00:00';

    private string $database;

    private MockClock $clock;

    private ArrayLogger $logger;

    private ?Delivery $delivery = null;

    protected function setUp(): void
    {
        if (!DoctrineTransportFactory::isAvailable()) {
            self::markTestSkipped((string) DoctrineTransportFactory::missingReason());
        }

        $this->database = (string) tempnam(sys_get_temp_dir(), 'mfw-delivery-');
        $this->clock = new MockClock('2026-01-15 10:00:00 UTC');
        $this->logger = new ArrayLogger();
        ProgrammedHandler::reset();
    }

    protected function tearDown(): void
    {
        ProgrammedHandler::reset();
        @unlink($this->database);
    }

    #[Test]
    public function workThatMustNotRunTwiceWaitsForAPersonWhenItsDeliveryIsLost(): void
    {
        $this->delivery = new Delivery(OnLost::Hold);
        ProgrammedHandler::$program = $this->theProcessEnds();
        $this->dispatch();

        $this->runWorker('async');
        $this->runWorker('async');
        $this->runWorker('async');

        self::assertSame(1, ProgrammedHandler::$calls, 'the work did not start again');
        self::assertSame(0, $this->rows('default'));
        self::assertSame(HeldDeliveryException::class, $this->failed()->last(ErrorDetailsStamp::class)?->getExceptionClass());

        // The person decides to run it again.
        ProgrammedHandler::$program = null;
        $this->runWorker('failed');

        self::assertSame(2, ProgrammedHandler::$calls);
        self::assertSame(0, $this->rows('failed'));
    }

    #[Test]
    public function aKnownFailureOfTheSameTypeIsStillTriedAgain(): void
    {
        $this->delivery = new Delivery(OnLost::Hold);
        ProgrammedHandler::$program = static function (): void {
            if (ProgrammedHandler::$calls === 1) {
                throw new RuntimeException('a failure that the handler told');
            }
        };
        $this->dispatch();

        $this->runWorker('async');
        $this->runWorker('async');

        self::assertSame(2, ProgrammedHandler::$calls);
        self::assertSame(0, $this->rows('failed'));
    }

    #[Test]
    public function theTotalTimeIsCountedFromTheFirstDispatchThroughEveryRetry(): void
    {
        $this->delivery = new Delivery(deadlineSeconds: 100);
        ProgrammedHandler::$program = static fn (): never => throw new RuntimeException('it is down');
        $this->dispatch();

        for ($worker = 1; $worker <= 5; ++$worker) {
            $this->runWorker('async');
            $this->clock->sleep(40);
        }

        self::assertSame(3, ProgrammedHandler::$calls, 'at 0, at 40 and at 80 seconds');
        self::assertSame(0, $this->rows('default'));
        self::assertSame(DeliveryDeadlineException::class, $this->failed()->last(ErrorDetailsStamp::class)?->getExceptionClass());
    }

    #[Test]
    public function workThatNobodyTookInTimeDoesNotStartUntilAPersonRepeatsIt(): void
    {
        $this->delivery = new Delivery(deadlineSeconds: 3600);
        $this->dispatch();
        $this->clock->sleep(3600);

        $this->runWorker('async');

        self::assertSame(0, ProgrammedHandler::$calls);
        self::assertSame(1, $this->rows('failed'));

        $this->runWorker('failed');

        self::assertSame(1, ProgrammedHandler::$calls, 'what a person repeats runs, also past the total time');
    }

    #[Test]
    public function aTypeThatDeclaresNothingHasThreeDays(): void
    {
        $this->dispatch();
        $this->dispatch();
        $this->clock->sleep(259_199);
        $this->runWorker('async', 1);
        self::assertSame(1, ProgrammedHandler::$calls);

        $this->clock->sleep(1);
        $this->runWorker('async');
        self::assertSame(1, ProgrammedHandler::$calls);
        self::assertSame(1, $this->rows('failed'));
    }

    #[Test]
    public function aMessageFromBeforeTheStampCountsFromItsFirstReading(): void
    {
        $this->delivery = new Delivery(deadlineSeconds: 100);
        ProgrammedHandler::$program = static fn (): never => throw new RuntimeException('it is down');
        $this->dispatch();
        $this->writeHeaders(static fn (array $headers): array => array_diff_key($headers, ['X-Message-Stamp-first-dispatch' => true]));
        $this->clock->sleep(5000);

        $this->runWorker('async');
        self::assertSame(1, ProgrammedHandler::$calls, 'nobody knows when it was dispatched, so it runs');
        self::assertSame($this->clock->now()->getTimestamp(), $this->queued()->last(FirstDispatchStamp::class)?->at());

        $this->clock->sleep(100);
        $this->runWorker('async');
        self::assertSame(1, ProgrammedHandler::$calls);
        self::assertSame(1, $this->rows('failed'));
    }

    #[Test]
    public function aDelayThatTheSenderAskedForDoesNotUseUpTheTotalTime(): void
    {
        $this->delivery = new Delivery(deadlineSeconds: 100);
        $this->dispatch(new DelayStamp(600_000));

        self::assertSame($this->clock->now()->getTimestamp() + 600, $this->queued()->last(FirstDispatchStamp::class)?->at());
    }

    #[Test]
    public function aWaitThatIsNotAFailureMovesTheInstantForward(): void
    {
        $this->delivery = new Delivery(deadlineSeconds: 100);
        ProgrammedHandler::$program = static fn (): never => throw new RuntimeException('another process has it');
        $this->dispatch();
        $clock = $this->clock;

        $this->runWorker('async', null, static function (WorkerMessageFailedEvent $event) use ($clock): void {
            $event->addStamps(new FirstDispatchStamp($clock->now()->getTimestamp() + 500));
        });
        $this->clock->sleep(550);
        $this->runWorker('async');

        self::assertSame(2, ProgrammedHandler::$calls);
        self::assertCount(1, $this->queued()->all(FirstDispatchStamp::class), 'only the last one is written');
    }

    #[Test]
    public function aTypeThatRepeatsWithoutSayingSoIsNamedOnceInTheLog(): void
    {
        ProgrammedHandler::$program = static fn (): never => throw new RuntimeException('it is down');
        $this->dispatch();
        $this->dispatch();
        $this->runWorker('async');

        self::assertSame(2, ProgrammedHandler::$calls);
        self::assertCount(1, $this->notices());
        self::assertStringContainsString('#[Delivery]', $this->notices()[0]);

        $this->delivery = new Delivery(OnLost::Repeat);
        $this->runWorker('async');

        self::assertSame(4, ProgrammedHandler::$calls);
        self::assertCount(1, $this->notices(), 'a type that says so is not named');
    }

    #[Test]
    public function theNoticeOfALostDeliverySaysThatTheWorkMayHaveRun(): void
    {
        ProgrammedHandler::$program = $this->theProcessEnds();
        $this->dispatch();
        $this->runWorker('async');
        $this->runWorker('async');

        self::assertCount(1, $this->notices());
        self::assertStringContainsString('the work may have run', $this->notices()[0]);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function theLastDeliveryThatIsLostSaysForEachMessageThatTheWorkMayHaveRun(bool $isDeclared): void
    {
        $this->delivery = $isDeclared ? new Delivery(OnLost::Repeat) : null;
        ProgrammedHandler::$program = $this->theProcessEnds();
        $this->dispatch();

        for ($worker = 1; $worker <= 30 && $this->rows('failed') === 0; ++$worker) {
            $this->runWorker('async');
        }

        self::assertSame(1, $this->rows('failed'));
        self::assertSame(LostDeliveryException::class, $this->failed()->last(ErrorDetailsStamp::class)?->getExceptionClass());
        $last = array_values(array_filter($this->logger->messages(), static fn (string $line): bool => str_contains($line, 'The last delivery of')));
        self::assertCount(1, $last);
        self::assertStringContainsString('the work may have run', $last[0]);
        self::assertSame(!$isDeclared, str_contains($last[0], '#[Delivery]'), 'only a type that did not say what to do is asked');
    }

    /** Symfony's own exception, which a transport such as AMQP gives. */
    #[Test]
    public function aRedeliveryThatSymfonyRefusesIsALostOneToo(): void
    {
        $event = new WorkerMessageFailedEvent(new Envelope(new stdClass()), 'async', new RejectRedeliveredMessageException('refused'));
        (new DeliveryListener(new DeliveryPolicies(), $this->logger))->onFailed($event);

        self::assertCount(1, $this->logger->messages());
        self::assertStringContainsString('The last delivery of', $this->logger->messages()[0]);
    }

    #[Test]
    public function aDeclarationForATypeThatDoesNotExistFailsAtOnce(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('No\Such\Message');

        BusContainer::build([], new MessengerOptions(delivery: ['No\Such\Message' => new Delivery(OnLost::Hold)]));
    }

    /**
     * @return list<string>
     */
    private function notices(): array
    {
        return array_values(array_filter($this->logger->messages(), static fn (string $line): bool => str_contains($line, '#[Delivery]')));
    }

    private function dispatch(DelayStamp ...$stamps): void
    {
        $this->container()->get('messenger.bus.default')->dispatch(new RecordCommand('x'), $stamps);
    }

    private function theProcessEnds(): Closure
    {
        return static function (): void {
            Fiber::suspend();
        };
    }

    /**
     * @param null|Closure(WorkerMessageFailedEvent): void $onFailed
     */
    private function runWorker(string $transport, ?int $limit = null, ?Closure $onFailed = null): void
    {
        $container = $this->container();

        if ($onFailed instanceof Closure) {
            $container->get('event_dispatcher')->addListener(WorkerMessageFailedEvent::class, $onFailed, 150);
        }

        $factory = $container->get(WorkerServices::FACTORY_ID);
        $worker = new Fiber(static fn () => $factory->run($factory->receivers($transport), new WorkerRunOptions(messageLimit: $limit, stopWhenIdle: true, sleepMicroseconds: 0)));
        $worker->start();
        unset($worker);

        // The redeliver_timeout passes, and the delay of a retry with it.
        $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE delivered_at IS NOT NULL', [self::LONG_AGO]);
        $this->connection()->executeStatement('UPDATE messenger_messages SET available_at = ?', [self::LONG_AGO]);
    }

    private function rows(string $queue): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM messenger_messages WHERE queue_name = ?', [$queue]);
    }

    private function queued(): Envelope
    {
        return $this->read('default');
    }

    private function failed(): Envelope
    {
        return $this->read('failed');
    }

    private function read(string $queue): Envelope
    {
        $row = $this->connection()->fetchAssociative('SELECT body, headers FROM messenger_messages WHERE queue_name = ?', [$queue]);
        self::assertIsArray($row, sprintf('No message in "%s".', $queue));

        return (new CommandSerializer())->decode(['body' => $row['body'], 'headers' => json_decode((string) $row['headers'], true)]);
    }

    /**
     * @param Closure(array<string, string>): array<string, string> $change
     */
    private function writeHeaders(Closure $change): void
    {
        $headers = json_decode((string) $this->connection()->fetchOne('SELECT headers FROM messenger_messages'), true);
        $this->connection()->executeStatement('UPDATE messenger_messages SET headers = ?', [json_encode($change($headers))]);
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
        $container = BusContainer::build(
            [ProgrammedHandler::class],
            new MessengerOptions(
                transports: [
                    // Longer than the test: only runWorker() ends the wait, never the speed of the machine.
                    'async' => new TransportOptions('doctrine://default', retryStrategy: ['max_retries' => 10, 'delay' => 3_600_000]),
                    'failed' => new TransportOptions('doctrine://default?queue_name=failed'),
                ],
                failureTransport: 'failed',
                routing: [RecordCommand::class => ['async']],
                delivery: $this->delivery instanceof Delivery ? [RecordCommand::class => $this->delivery] : [],
            ),
            function (ContainerBuilder $container): void {
                WorkerServices::register($container);
                $container->getDefinition(WorkerServices::FACTORY_ID)->setPublic(true);
                $container->register(ClockInterface::class, ClockInterface::class)->setSynthetic(true)->setPublic(true);
                $container->register(LoggerInterface::class, LoggerInterface::class)->setSynthetic(true)->setPublic(true);
                $container->register(DbalConnection::class, DbalConnection::class)
                    ->setFactory([DriverManager::class, 'getConnection'])
                    ->setArguments([$this->parameters()])
                    ->setPublic(true);
            },
        );
        $container->set(ClockInterface::class, $this->clock);
        $container->set(LoggerInterface::class, $this->logger);

        return $container;
    }
}
