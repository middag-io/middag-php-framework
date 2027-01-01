<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Schedule;

use Closure;
use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\DriverManager;
use Fiber;
use Middag\Framework\Bus\Attribute\Delivery;
use Middag\Framework\Bus\Contract\RecurringTurnInterface;
use Middag\Framework\Bus\Contract\RecurringTurnStoreInterface;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Schedule\CacheTurnStore;
use Middag\Framework\Bus\Schedule\QueueAwareTurn;
use Middag\Framework\Bus\Schedule\QueuedTurns;
use Middag\Framework\Bus\Schedule\RecurrenceKind;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\Framework\Bus\Schedule\ScheduleTurns;
use Middag\Framework\Bus\Schedule\TurnStamp;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Bus\Worker\WorkerRunOptions;
use Middag\Framework\Bus\Worker\WorkerServices;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use Middag\Framework\Tests\Bus\Worker\Fixture\ProgrammedHandler;
use Middag\Framework\Tests\Fixture\HostQueue\ArrayLogger;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\PdoStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Throwable;

/**
 * A recurring command whose run goes to a `doctrine://` queue: the next one does
 * not start until the work ends, fails for the last time, or is lost.
 *
 * Each process here is a new container over the same file, the same locks and the
 * same state. A worker that dies suspends the fiber it runs in.
 *
 * @internal
 */
#[CoversClass(QueuedTurns::class)]
#[CoversClass(QueueAwareTurn::class)]
#[CoversClass(CacheTurnStore::class)]
#[CoversClass(TurnStamp::class)]
#[CoversClass(RecurringCommandPass::class)]
final class QueuedTurnsTest extends TestCase
{
    private const string LONG_AGO = '2000-01-01 00:00:00';

    private string $database;

    private MockClock $clock;

    private ArrayLogger $logger;

    private PdoStore $locks;

    private ArrayAdapter $state;

    private ?Delivery $delivery = null;

    private int $maxRetries = 3;

    /** @var list<string> */
    private array $to = ['async'];

    protected function setUp(): void
    {
        if (!DoctrineTransportFactory::isAvailable()) {
            self::markTestSkipped((string) DoctrineTransportFactory::missingReason());
        }

        $this->database = (string) tempnam(sys_get_temp_dir(), 'mfw-turns-');
        $this->clock = new MockClock('2026-05-01 00:00:00 UTC');
        $this->logger = new ArrayLogger();
        $this->locks = new PdoStore(new PDO('sqlite::memory:'));
        $this->state = new ArrayAdapter();
        ProgrammedHandler::reset();
    }

    protected function tearDown(): void
    {
        ProgrammedHandler::reset();
        @unlink($this->database);
    }

    #[Test]
    public function theNextDoesNotStartWhileTheOneBeforeWaitsInTheQueue(): void
    {
        self::assertTrue($this->tick());
        $this->clock->sleep(900);

        self::assertFalse($this->tick());
        self::assertSame(1, $this->rows());

        $this->runWorker();

        self::assertSame(1, ProgrammedHandler::$calls);
        self::assertTrue($this->tick(), 'the work ended, and gave the turn back');
    }

    #[Test]
    public function neitherDoesItWhileAWorkerRunsIt(): void
    {
        $meanwhile = null;
        $this->tick();
        ProgrammedHandler::$program = function () use (&$meanwhile): void {
            if (ProgrammedHandler::$calls > 1) {
                return;
            }

            $this->clock->sleep(900);
            $meanwhile = $this->tick();
            // Another worker, at the same time, finds nothing.
            $this->runWorker();
        };

        $this->runWorker();

        self::assertFalse($meanwhile);
        self::assertSame(1, ProgrammedHandler::$calls);
        self::assertTrue($this->tick());
    }

    #[Test]
    public function aWorkerThatDiesKeepsTheTurnUntilAnotherEndsTheWork(): void
    {
        $this->tick();
        ProgrammedHandler::$program = static function (): void {
            if (ProgrammedHandler::$calls === 1) {
                Fiber::suspend();
            }
        };
        $this->runWorker();
        self::assertFalse($this->tick(), 'nobody knows yet that it died');

        // The queue counts the lost delivery as a failed attempt, and tries again.
        $this->runWorker();
        self::assertFalse($this->tick());
        $this->runWorker();

        self::assertSame(2, ProgrammedHandler::$calls);
        self::assertTrue($this->tick());
    }

    #[Test]
    public function workThatIsStillTriedKeepsTheTurnForDays(): void
    {
        $this->maxRetries = 5;
        ProgrammedHandler::$program = static fn (): never => throw new RuntimeException('it is down');
        $this->tick();

        for ($day = 1; $day <= 2; ++$day) {
            $this->runWorker();
            // Later than the 24 hours alone: the wait of the next attempt is 1 hour.
            $this->clock->sleep(88_000);
            self::assertFalse($this->tick());
        }
    }

    #[Test]
    public function theLastFailureGivesTheTurnBack(): void
    {
        $this->maxRetries = 1;
        ProgrammedHandler::$program = static fn (): never => throw new RuntimeException('it is down');
        $this->tick();

        $this->runWorker();
        self::assertFalse($this->tick(), 'it is tried again');
        $this->runWorker();

        self::assertSame(1, $this->rows('failed'));
        self::assertTrue($this->tick());

        // Repeated by hand, it does not give back the turn of the run that waits.
        ProgrammedHandler::$program = null;
        $this->runWorker('failed');

        self::assertSame(3, ProgrammedHandler::$calls);
        self::assertFalse($this->tick());
    }

    #[Test]
    public function workThatWasLostLosesTheTurnByItsTimeAndTheLogSaysSo(): void
    {
        $this->tick();
        $this->connection()->executeStatement('DELETE FROM messenger_messages');
        $this->clock->sleep(86_399);
        self::assertFalse($this->tick());
        self::assertSame([], $this->notices());

        $this->clock->sleep(1);

        self::assertTrue($this->tick());
        self::assertCount(1, $this->notices());
    }

    #[Test]
    public function aTypeWithAShorterTotalTimeLosesItSooner(): void
    {
        $this->delivery = new Delivery(deadlineSeconds: 600);
        $this->tick();
        $this->connection()->executeStatement('DELETE FROM messenger_messages');
        $this->clock->sleep(599);
        self::assertFalse($this->tick());
        $this->clock->sleep(1);

        self::assertTrue($this->tick());
    }

    #[Test]
    public function fromTheMomentAWorkerHasItTheTurnLastsAnHourAtTheLeast(): void
    {
        $this->delivery = new Delivery(deadlineSeconds: 600);
        $meanwhile = null;
        $this->tick();
        ProgrammedHandler::$program = function () use (&$meanwhile): void {
            if (ProgrammedHandler::$calls === 1) {
                $this->clock->sleep(3599);
                $meanwhile = $this->tick();
            }
        };

        $this->runWorker();

        self::assertFalse($meanwhile);
    }

    #[Test]
    public function aLateDeliveryDoesNotGiveBackTheTurnOfAnotherRun(): void
    {
        $this->tick();
        $this->clock->sleep(86_400);
        // The first waited too long in the queue; the second has the turn now.
        self::assertTrue($this->tick());
        self::assertSame(2, $this->rows());

        $this->runWorker(limit: 1);

        self::assertSame(1, ProgrammedHandler::$calls);
        self::assertFalse($this->tick(), 'the second still waits');

        $this->runWorker();
        self::assertTrue($this->tick());
    }

    #[Test]
    public function aRunThatWasNotSentGivesTheTurnBackAtOnce(): void
    {
        $this->tick();
        $this->runWorker();
        $this->connection()->executeStatement("CREATE TRIGGER refuse BEFORE INSERT ON messenger_messages BEGIN SELECT RAISE(ABORT, 'full'); END");

        $failure = null;

        try {
            $this->tick();
        } catch (Throwable $throwable) {
            $failure = $throwable;
        }

        self::assertInstanceOf(Throwable::class, $failure, 'the queue takes nothing');
        $this->connection()->executeStatement('DROP TRIGGER refuse');

        self::assertTrue($this->tick());
    }

    #[Test]
    public function anErrorAfterTheSendingKeepsTheTurn(): void
    {
        $container = $this->container();
        $declaration = $this->declaration();

        try {
            $container->get(RecurringTurnInterface::class)->run($declaration, static function () use ($container, $declaration): never {
                $container->get('messenger.bus.default')->dispatch($declaration->createEnvelope());

                throw new RuntimeException('after the sending');
            });
        } catch (RuntimeException) {
            // The message is in the queue.
        }

        self::assertFalse($this->tick());
    }

    #[Test]
    public function aHostThatDeliversOrGivesUpByItselfSaysSo(): void
    {
        $container = $this->container();
        $sent = $this->sent();
        $turns = $container->get('test.turns');
        self::assertInstanceOf(QueuedTurns::class, $turns);

        $turns->goesOn($sent, 7200);
        $turns->goesOn($sent);
        $this->clock->sleep(86_400 + 7199);
        self::assertFalse($this->tick(), 'news of the work never makes its turn shorter');

        $turns->ended($sent, 'another');
        self::assertFalse($this->tick());

        $turns->ended($sent, 'async');
        self::assertTrue($this->tick());

        $turns->ended(new Envelope(new RecordCommand('x')), 'async');
        self::assertFalse($this->tick(), 'a message with no turn ends none');
    }

    /** The time passed, and the worker gives news at the moment that the next run takes the turn away. */
    #[Test]
    public function newsThatComesWhileTheTimeEndsKeepsTheTurn(): void
    {
        $this->tick();
        $this->clock->sleep(86_400);

        self::assertFalse($this->tick($this->storeThatChangesOnce(static fn (array $turn): array => ['until' => $turn['until'] + 600] + $turn)));
        self::assertSame([], $this->notices());
        self::assertSame(1, $this->rows());
    }

    /** Another worker changes the turn between the reading and the writing. */
    #[Test]
    public function anEndThatLosesTheRaceIsTriedAgain(): void
    {
        $this->container($this->storeThatChangesOnce(static fn (array $turn): array => ['until' => $turn['until'] + 600] + $turn))
            ->get('test.turns')->ended($this->sent(), 'async');

        self::assertTrue($this->tick());
    }

    #[Test]
    public function anEndDoesNotTakeTheTurnThatAnotherRunGotMeanwhile(): void
    {
        $this->container($this->storeThatChangesOnce(static fn (array $turn): array => ['number' => 'another'] + $turn))
            ->get('test.turns')->ended($this->sent(), 'async');

        self::assertFalse($this->tick());
    }

    #[Test]
    public function theWaitOfTheSendingIsNotPartOfTheTimeOfTheWork(): void
    {
        $this->delivery = new Delivery(deadlineSeconds: 600);
        $this->sent(new DelayStamp(7_200_000));

        $this->clock->sleep(7200 + 599);
        self::assertFalse($this->tick());
        $this->clock->sleep(1);
        self::assertTrue($this->tick());
    }

    #[Test]
    public function aMessageWhoseTurnWasNotKeptHasNoNumber(): void
    {
        $refuses = $this->createStub(RecurringTurnStoreInterface::class);
        $refuses->method('swap')->willReturn(false);

        self::assertNotInstanceOf(TurnStamp::class, $this->sent(store: $refuses)->last(TurnStamp::class));
        self::assertInstanceOf(TurnStamp::class, $this->sent()->last(TurnStamp::class));
    }

    /** In symfony/messenger 8 the worker of the schedule says it with the stamps of what it sent. */
    #[Test]
    public function whoSentTheRunDoesNotEndIt(): void
    {
        $container = $this->container();
        $sent = $this->sent();

        $container->get('event_dispatcher')->dispatch(new WorkerMessageHandledEvent($sent, 'scheduler_default'));

        self::assertFalse($this->tick());
    }

    #[Test]
    public function aRunSentToTwoQueuesEndsWithTheLastOne(): void
    {
        $this->to = ['async', 'other'];
        $this->tick();

        $this->runWorker('other');
        self::assertFalse($this->tick());
        $this->runWorker();

        self::assertTrue($this->tick());
    }

    #[Test]
    public function workThatRunsAtOnceIsNotInAQueue(): void
    {
        $this->to = ['now'];

        self::assertTrue($this->tick());
        self::assertTrue($this->tick());
        self::assertSame(2, ProgrammedHandler::$calls);
    }

    #[Test]
    public function whatTheSameApplicationSendsByItselfHasNoTurn(): void
    {
        $this->container()->get('messenger.bus.default')->dispatch(new RecordCommand('x'));

        self::assertTrue($this->tick());
        self::assertSame(2, $this->rows());
    }

    #[Test]
    public function aStoreThatDoesNotAnswerStopsNoWork(): void
    {
        $broken = $this->createStub(RecurringTurnStoreInterface::class);
        $broken->method('get')->willThrowException(new RuntimeException('no answer'));

        self::assertTrue($this->tick($broken));
        self::assertTrue($this->tick($broken));
        self::assertSame(2, $this->rows());
        self::assertNotSame([], $this->logger->messages('error'));
    }

    public static function same(ScheduleTurns $turns): ScheduleTurns
    {
        return $turns;
    }

    private function tick(?RecurringTurnStoreInterface $store = null): bool
    {
        $container = $this->container($store);
        $declaration = $this->declaration();

        return $container->get(RecurringTurnInterface::class)->run($declaration, static function () use ($container, $declaration): void {
            $container->get('messenger.bus.default')->dispatch($declaration->createEnvelope());
        });
    }

    /** The run that a schedule sent, as it went to the queue. */
    private function sent(?StampInterface $stamp = null, ?RecurringTurnStoreInterface $store = null): Envelope
    {
        $container = $this->container($store);
        $declaration = $this->declaration();
        $sent = null;
        $container->get(RecurringTurnInterface::class)->run($declaration, static function () use ($container, $declaration, $stamp, &$sent): void {
            $sent = $container->get('messenger.bus.default')->dispatch($declaration->createEnvelope()->with(...array_filter([$stamp])));
        });
        self::assertInstanceOf(Envelope::class, $sent);

        return $sent;
    }

    /**
     * The store, where another process changes the turn just before the first change.
     *
     * @param Closure(array<string, mixed>): array<string, mixed> $change
     */
    private function storeThatChangesOnce(Closure $change): RecurringTurnStoreInterface
    {
        return new class(new CacheTurnStore(new LockFactory($this->locks), $this->state, 'app'), $change) implements RecurringTurnStoreInterface {
            private bool $changed = false;

            /** @param Closure(array<string, mixed>): array<string, mixed> $change */
            public function __construct(private readonly RecurringTurnStoreInterface $store, private readonly Closure $change) {}

            public function get(string $id): ?string
            {
                return $this->store->get($id);
            }

            public function swap(string $id, ?string $from, ?string $to): bool
            {
                if (!$this->changed && $from !== null) {
                    $this->changed = true;
                    $this->store->swap($id, $from, json_encode(($this->change)(json_decode($from, true, 8, JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR));
                }

                return $this->store->swap($id, $from, $to);
            }
        };
    }

    private function declaration(): RecurringCommandDeclaration
    {
        return new RecurringCommandDeclaration(RecordCommand::class, 'default', RecurrenceKind::Cron, cron: '*/15 * * * *', arguments: ['value' => 'x']);
    }

    private function runWorker(string $transport = 'async', ?int $limit = null): void
    {
        $factory = $this->container()->get(WorkerServices::FACTORY_ID);
        $worker = new Fiber(static fn () => $factory->run($factory->receivers($transport), new WorkerRunOptions(messageLimit: $limit, stopWhenIdle: true, sleepMicroseconds: 0)));
        $worker->start();

        // Only who is outside any worker moves the time of the queue.
        if (!Fiber::getCurrent() instanceof Fiber) {
            $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE delivered_at IS NOT NULL', [self::LONG_AGO]);
            $this->connection()->executeStatement('UPDATE messenger_messages SET available_at = ?', [self::LONG_AGO]);
        }
    }

    private function rows(string $queue = 'default'): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM messenger_messages WHERE queue_name = ?', [$queue]);
    }

    /**
     * @return list<string>
     */
    private function notices(): array
    {
        return array_values(array_filter($this->logger->messages('warning'), static fn (string $line): bool => str_contains($line, 'ended by its time')));
    }

    private function connection(): DbalConnection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->database]);
    }

    private function container(?RecurringTurnStoreInterface $store = null): ContainerBuilder
    {
        $locks = new LockFactory($this->locks);
        $synthetic = [
            ClockInterface::class => $this->clock,
            LoggerInterface::class => $this->logger,
            ScheduleTurns::class => new ScheduleTurns($locks, $this->state, $this->clock, 'app'),
            RecurringTurnStoreInterface::class => $store ?? new CacheTurnStore($locks, $this->state, 'app'),
            DbalConnection::class => $this->connection(),
        ];
        $retry = ['max_retries' => $this->maxRetries, 'delay' => 3_600_000, 'multiplier' => 1, 'jitter' => 0];

        $container = BusContainer::build(
            [ProgrammedHandler::class],
            new MessengerOptions(
                transports: [
                    'async' => new TransportOptions('doctrine://default', retryStrategy: $retry),
                    'other' => new TransportOptions('doctrine://default?queue_name=other', retryStrategy: $retry),
                    'now' => new TransportOptions('sync://'),
                    'failed' => new TransportOptions('doctrine://default?queue_name=failed'),
                ],
                failureTransport: 'failed',
                routing: [RecordCommand::class => $this->to],
                delivery: $this->delivery instanceof Delivery ? [RecordCommand::class => $this->delivery] : [],
            ),
            static function (ContainerBuilder $container) use ($synthetic): void {
                WorkerServices::register($container);
                $container->getDefinition(WorkerServices::FACTORY_ID)->setPublic(true);

                foreach (array_keys($synthetic) as $id) {
                    $container->register($id, $id)->setSynthetic(true)->setPublic(true);
                }

                $container->register(RecurringTurnInterface::class, ScheduleTurns::class)
                    ->setFactory([self::class, 'same'])
                    ->setArguments([new Reference(ScheduleTurns::class)])
                    ->setPublic(true);
                $container->setAlias('test.turns', QueuedTurns::class)->setPublic(true);
            },
        );

        foreach ($synthetic as $id => $service) {
            $container->set($id, $service);
        }

        return $container;
    }
}
