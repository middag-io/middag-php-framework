<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Console;

use Closure;
use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\DriverManager;
use Middag\Framework\Bus\Console\RetryFailedMessagesCommand;
use Middag\Framework\Bus\Contract\RecurringTurnInterface;
use Middag\Framework\Bus\Contract\RecurringTurnStoreInterface;
use Middag\Framework\Bus\DependencyInjection\MessengerConsoleCommands;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Schedule\CacheTurnStore;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\Framework\Bus\Schedule\RepeatedTurn;
use Middag\Framework\Bus\Schedule\ScheduleTurns;
use Middag\Framework\Bus\Schedule\TurnStamp;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Bus\Transport\ScheduleTransportFactory;
use Middag\Framework\Tests\Bus\Fixture\AsyncRoutedCommand;
use Middag\Framework\Tests\Bus\Fixture\AsyncRoutedCommandHandler;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use Middag\Framework\Tests\Bus\Worker\Fixture\ProgrammedHandler;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\PdoStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;

/**
 * A recurring command that a person repeats from the failures takes the turn of its
 * schedule: it never runs beside another run of the same one.
 *
 * Each process here is a new container over the same file, the same locks and the
 * same state.
 *
 * @internal
 */
#[CoversClass(RetryFailedMessagesCommand::class)]
#[CoversClass(RepeatedTurn::class)]
#[CoversClass(RecurringCommandPass::class)]
final class RetryFailedMessagesCommandTest extends TestCase
{
    private string $database;

    private PdoStore $locks;

    private ArrayAdapter $state;

    private MockClock $clock;

    /** @var list<array<string, mixed>> what the attribute of the command says, for each schedule */
    private array $schedules = [['cron' => '*/15 * * * *', 'arguments' => ['value' => 'x']]];

    protected function setUp(): void
    {
        if (!DoctrineTransportFactory::isAvailable()) {
            self::markTestSkipped((string) DoctrineTransportFactory::missingReason());
        }

        $this->database = (string) tempnam(sys_get_temp_dir(), 'mfw-repeat-');
        $this->locks = new PdoStore(new PDO('sqlite::memory:'));
        $this->state = new ArrayAdapter();
        $this->clock = new MockClock('2026-05-01 00:00:00 UTC');
        ProgrammedHandler::reset();
    }

    protected function tearDown(): void
    {
        ProgrammedHandler::reset();
        @unlink($this->database);
    }

    #[Test]
    public function itRunsWhenNobodyHasTheTurnAndGivesItBack(): void
    {
        $id = $this->hasFailed(new RecordCommand('x'));

        self::assertSame(0, $this->repeat([$id])->getStatusCode());
        self::assertSame(1, ProgrammedHandler::$calls);
        self::assertSame([], $this->kept());
        self::assertTrue($this->takeTheTurn(static fn (): null => null));
    }

    /** Symfony takes "retry" when nobody can answer. */
    #[Test]
    public function withNobodyToAnswerItRepeatsOnlyWithForce(): void
    {
        $id = $this->hasFailed(new RecordCommand('x'));
        $kept = $this->kept();
        $tester = new CommandTester($this->command());
        $tester->execute(['id' => [$id]], ['interactive' => false, 'capture_stderr_separately' => true]);

        self::assertSame(3, $tester->getStatusCode());
        self::assertStringContainsString('--force', $tester->getErrorOutput());
        self::assertSame(0, ProgrammedHandler::$calls);
        self::assertSame($kept, $this->kept());

        self::assertSame(0, $this->repeat([$id])->getStatusCode());
        self::assertSame(1, ProgrammedHandler::$calls);
    }

    #[Test]
    public function aPersonAtTheTerminalIsStillAsked(): void
    {
        $id = $this->hasFailed(new RecordCommand('x'));
        $tester = new CommandTester($this->command());
        $tester->setInputs(['retry']);
        $tester->execute(['id' => [$id]], ['interactive' => true]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(1, ProgrammedHandler::$calls);
    }

    /** The two ways that a schedule has: the lock of a process, and the run in a queue. */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itDoesNotRunBesideTheScheduleAndTheFailureStaysAsItWas(bool $inAQueue): void
    {
        $id = $this->hasFailed(new RecordCommand('x'));
        $repeated = null;
        $repeat = function () use ($id, &$repeated): void {
            $repeated = $this->repeat([$id]);
        };

        if ($inAQueue) {
            $container = $this->container();
            $this->takeTheTurn(fn () => $container->get('messenger.bus.default')->dispatch($this->declaration()->createEnvelope()));
            $repeat();
        } else {
            $this->takeTheTurn($repeat);
        }

        self::assertInstanceOf(CommandTester::class, $repeated);
        self::assertSame(3, $repeated->getStatusCode());
        self::assertStringContainsString('RecordCommand is already running, and was not repeated', (string) preg_replace('/\s+/', ' ', $repeated->getDisplay()));
        self::assertSame(0, ProgrammedHandler::$calls);
        self::assertSame([$id], $this->kept(), 'with the same id');
    }

    #[Test]
    public function theScheduleDoesNotRunBesideIt(): void
    {
        $taken = null;
        ProgrammedHandler::$program = function () use (&$taken): void {
            $taken = $this->takeTheTurn(static fn (): null => null);
        };

        $this->repeat([$this->hasFailed(new RecordCommand('x'))]);

        self::assertFalse($taken);
    }

    #[Test]
    public function oneThatFailsAgainGivesTheTurnBackAndStays(): void
    {
        ProgrammedHandler::$program = static fn (): never => throw new RuntimeException('down');

        $this->repeat([$this->hasFailed(new RecordCommand('x'))]);

        self::assertSame(1, ProgrammedHandler::$calls);
        self::assertCount(1, $this->kept());
        self::assertTrue($this->takeTheTurn(static fn (): null => null));
    }

    /** Each one takes the turn and gives it back before the next, also when it fails. */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function manyOfTheSameRunOneAfterTheOther(bool $fails): void
    {
        ProgrammedHandler::$program = static fn (): null => $fails ? throw new RuntimeException('down') : null;
        $ids = [$this->hasFailed(new RecordCommand('x')), $this->hasFailed(new RecordCommand('x'))];

        self::assertSame(0, $this->repeat($ids)->getStatusCode());
        self::assertSame(2, ProgrammedHandler::$calls);
    }

    /** With no id Symfony goes through all of them: it ends here too, and not for ever. */
    #[Test]
    public function allOfThemEndAtTheOneWhoseTurnIsTaken(): void
    {
        $id = $this->hasFailed(new RecordCommand('x'));
        $code = null;
        $this->takeTheTurn(function () use (&$code): void {
            $code = $this->repeat([], interactive: true)->getStatusCode();
        });

        self::assertSame(3, $code);
        self::assertSame([$id], $this->kept());
    }

    /** What a person takes away does not run. */
    #[Test]
    public function takingAFailureAwayNeedsNoTurn(): void
    {
        $id = $this->hasFailed(new RecordCommand('x'));
        $this->takeTheTurn(function () use ($id): void {
            $tester = new CommandTester($this->command());
            $tester->setInputs(['delete']);
            self::assertSame(0, $tester->execute(['id' => [$id]], ['interactive' => true]));
        });

        self::assertSame([], $this->kept());
    }

    /** The message of a run that went to a queue says its schedule; the others are known by the command. */
    #[Test]
    public function theTurnIsTheOneOfItsSchedule(): void
    {
        $this->schedules = [
            ['cron' => '*/15 * * * *', 'arguments' => ['value' => 'x']],
            ['cron' => '0 3 * * *', 'arguments' => ['value' => 'y']],
        ];
        $ofX = $this->hasFailed(new RecordCommand('x'));
        $ofY = $this->hasFailed(new RecordCommand('y'));
        $says = $this->hasFailed(new RecordCommand('changed'), new TurnStamp($this->declaration(1)->id(), str_repeat('a', 16)));
        $ofNone = $this->hasFailed(new RecordCommand('by hand'));
        $codes = [];
        $this->takeTheTurn(function () use (&$codes, $ofX, $ofY, $says, $ofNone): void {
            foreach (['x' => $ofX, 'y' => $ofY, 'says' => $says, 'none' => $ofNone] as $name => $id) {
                $codes[$name] = $this->repeat([$id])->getStatusCode();
            }
        });

        self::assertSame(['x' => 3, 'y' => 0, 'says' => 0, 'none' => 3], $codes, 'one that fits no schedule waits for them all');
    }

    /**
     * The scheduler is late: 00:15 is due, and a person repeats a failure at 00:16.
     *
     * @param list<string> $run what the scheduler still runs at 00:17
     */
    #[Test]
    #[TestWith(['x', false, ['y']])]
    #[TestWith(['x', true, ['x', 'y']])]
    #[TestWith(['by hand', false, ['x', 'y']])]
    #[TestWith(['by hand', true, ['x', 'y']])]
    public function onlyTheScheduleWhoseCommandRanWellHasItsTimeCovered(string $value, bool $fails, array $run): void
    {
        $this->schedules = [
            ['cron' => '*/15 * * * *', 'arguments' => ['value' => 'x']],
            ['cron' => '*/15 * * * *', 'arguments' => ['value' => 'y']],
        ];
        self::assertSame([], $this->schedulerRuns(), 'it begins');
        $id = $this->hasFailed(new RecordCommand($value));
        ProgrammedHandler::$program = static fn (): null => $fails ? throw new RuntimeException('down') : null;

        $this->clock->modify('2026-05-01 00:16:00 UTC');
        $this->repeat([$id]);
        self::assertSame(1, ProgrammedHandler::$calls);

        $this->clock->modify('2026-05-01 00:17:00 UTC');
        self::assertSame($run, $this->schedulerRuns());
    }

    /** The turn of the first one is free and the one of the second is not: nothing ran. */
    #[Test]
    public function aTurnTakenInVainCoversNothing(): void
    {
        $this->schedules = [
            ['cron' => '*/15 * * * *', 'arguments' => ['value' => 'x']],
            ['cron' => '*/15 * * * *', 'arguments' => ['value' => 'y']],
        ];
        self::assertSame([], $this->schedulerRuns());
        $id = $this->hasFailed(new RecordCommand('by hand'));
        $this->clock->modify('2026-05-01 00:16:00 UTC');
        $this->takeTheTurn(function () use ($id, &$code): void {
            $code = $this->repeat([$id])->getStatusCode();
        }, 1);

        self::assertSame(3, $code);
        self::assertContains('x', $this->schedulerRuns());
    }

    /** A number that is written in another way is another command. */
    #[Test]
    #[TestWith(['10', 0])]
    #[TestWith(['1e1', 3])]
    #[TestWith(['010', 3])]
    #[TestWith(['10.0', 3])]
    public function theSameCommandIsTheOneWithTheVerySameValues(string $value, int $code): void
    {
        $this->schedules = [
            ['cron' => '*/15 * * * *', 'arguments' => ['value' => '10']],
            ['cron' => '0 3 * * *', 'arguments' => ['value' => 'y']],
        ];
        $id = $this->hasFailed(new RecordCommand($value));
        $this->takeTheTurn(function () use ($id, &$answer): void {
            $answer = $this->repeat([$id])->getStatusCode();
        }, 1);

        self::assertSame($code, $answer);
    }

    #[Test]
    public function aFailureOfAnotherClassDoesNotWaitForTheTurn(): void
    {
        $id = $this->hasFailed(new AsyncRoutedCommand('free'));
        $this->takeTheTurn(function () use ($id, &$code): void {
            $code = $this->repeat([$id])->getStatusCode();
        });

        self::assertSame(0, $code);
        self::assertSame([], $this->kept());
    }

    /** The worker ends in the middle, with no event of the end of the work. */
    #[Test]
    #[TestWith([WorkerMessageReceivedEvent::class, -30_000])]
    #[TestWith([WorkerMessageHandledEvent::class, 0])]
    public function whenAnotherListenerThrowsTheTurnComesBackAndNobodyStaysInTheWorker(string $event, int $priority): void
    {
        $id = $this->hasFailed(new RecordCommand('x'));
        $command = $this->command();
        $events = (static fn (): mixed => $command->events)->bindTo(null, RetryFailedMessagesCommand::class)();
        self::assertInstanceOf(EventDispatcherInterface::class, $events);
        $before = \count($events->getListeners(WorkerMessageReceivedEvent::class));
        $events->addListener($event, $throws = static fn (): never => throw new RuntimeException('the listener failed'), $priority);
        $caught = null;

        try {
            (new CommandTester($command))->execute(['id' => [$id], '--force' => true], ['interactive' => false]);
        } catch (RuntimeException $runtimeException) {
            $caught = $runtimeException->getMessage();
        }

        $events->removeListener($event, $throws);
        self::assertSame('the listener failed', $caught);
        self::assertCount($before, $events->getListeners(WorkerMessageReceivedEvent::class));
        self::assertTrue($this->takeTheTurn(static fn (): null => null));
    }

    #[Test]
    public function whatIsNotRecurringTakesNoTurn(): void
    {
        $this->schedules = [];
        $id = $this->hasFailed(new RecordCommand('x'));

        self::assertSame(0, $this->repeat([$id])->getStatusCode());
        self::assertSame(1, ProgrammedHandler::$calls);
    }

    /** Symfony 8 can send a failure to its queue, where nobody would give it a turn. */
    #[Test]
    public function aRecurringCommandIsNotSentToItsQueue(): void
    {
        $command = $this->command();

        if (!$command->getDefinition()->hasOption('redispatch')) {
            self::markTestSkipped('This Symfony has no --redispatch.');
        }

        $id = $this->hasFailed(new RecordCommand('x'));
        $tester = new CommandTester($command);

        self::assertSame(3, $tester->execute(['id' => [$id], '--force' => true, '--redispatch' => true], ['interactive' => false]));
        self::assertStringContainsString('without --redispatch', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame([$id], $this->kept());
    }

    /** Nothing can be put around a synthetic service, and the queue is put around this one. */
    public static function same(ScheduleTurns $turns): ScheduleTurns
    {
        return $turns;
    }

    private function hasFailed(object $message, StampInterface ...$stamps): string
    {
        $before = $this->kept();
        $this->container()->get('messenger.transport.failed')->send(new Envelope($message, [new SentToFailureTransportStamp('async'), ...array_values($stamps)]));

        return array_values(array_diff($this->kept(), $before))[0];
    }

    /**
     * @param list<string> $ids
     */
    private function repeat(array $ids, bool $interactive = false): CommandTester
    {
        $tester = new CommandTester($this->command());
        $tester->execute(['id' => $ids, '--force' => true], ['interactive' => $interactive]);

        return $tester;
    }

    private function command(): RetryFailedMessagesCommand
    {
        $command = $this->container()->get(MessengerConsoleCommands::FAILED_RETRY);
        self::assertInstanceOf(RetryFailedMessagesCommand::class, $command);

        return $command;
    }

    /**
     * A new process of the scheduler, which runs all that is due.
     *
     * @return list<string> the values of the commands that it gave
     */
    private function schedulerRuns(): array
    {
        $schedule = new Schedule();

        foreach (array_keys($this->schedules) as $which) {
            $schedule->add(RecurringMessage::cron((string) $this->schedules[$which]['cron'], $this->declaration($which)->createEnvelope()));
        }

        $turns = new ScheduleTurns(new LockFactory($this->locks), $this->state, $this->clock, 'app');
        $transport = (new ScheduleTransportFactory(new ServiceLocator(['default' => static fn (): Schedule => $schedule]), $this->clock, $turns, new NullLogger()))
            ->createTransport('schedule://default', [], new PhpSerializer());
        $values = [];

        while (($envelopes = iterator_to_array($transport->get(), false)) !== []) {
            foreach ($envelopes as $envelope) {
                $message = $envelope->getMessage();
                self::assertInstanceOf(RecordCommand::class, $message);
                $values[] = $message->value;
                $transport->ack($envelope);
            }
        }

        sort($values);

        return $values;
    }

    private function takeTheTurn(Closure $work, int $which = 0): bool
    {
        return $this->container()->get('test.turn')->run($this->declaration($which), static function () use ($work): void {
            $work();
        });
    }

    private function declaration(int $which = 0): RecurringCommandDeclaration
    {
        return $this->container()->get('test.catalog')->all()[$which];
    }

    /**
     * @return list<string> the ids of the failures, once their wait has passed
     */
    private function kept(): array
    {
        $receiver = $this->container()->get('messenger.transport.failed');
        // The first read makes the table.
        iterator_to_array($receiver->all(), false);
        $this->connection()->executeStatement("UPDATE messenger_messages SET available_at = '2000-01-01 00:00:00' WHERE queue_name = 'failed'");

        return array_values(array_map(
            static fn (Envelope $envelope): string => (string) $envelope->last(TransportMessageIdStamp::class)?->getId(),
            iterator_to_array($receiver->all(), false),
        ));
    }

    private function connection(): DbalConnection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->database]);
    }

    private function container(): ContainerBuilder
    {
        $locks = new LockFactory($this->locks);
        $services = [
            ClockInterface::class => $this->clock,
            ScheduleTurns::class => new ScheduleTurns($locks, $this->state, $this->clock, 'app'),
            RecurringTurnStoreInterface::class => new CacheTurnStore($locks, $this->state, 'app'),
            DbalConnection::class => $this->connection(),
        ];

        $container = BusContainer::build(
            [ProgrammedHandler::class, AsyncRoutedCommandHandler::class],
            new MessengerOptions(
                transports: [
                    'async' => new TransportOptions('doctrine://default'),
                    'failed' => new TransportOptions('doctrine://default?queue_name=failed'),
                ],
                failureTransport: 'failed',
                routing: [RecordCommand::class => ['async'], AsyncRoutedCommand::class => ['async']],
            ),
            function (ContainerBuilder $container) use ($services): void {
                $container->getDefinition(MessengerConsoleCommands::FAILED_RETRY)->setPublic(true);

                foreach (array_keys($services) as $id) {
                    $container->register($id, $id)->setSynthetic(true)->setPublic(true);
                }

                $container->register(RecurringTurnInterface::class, ScheduleTurns::class)
                    ->setFactory([self::class, 'same'])
                    ->setArguments([new Reference(ScheduleTurns::class)]);
                $command = $container->register(RecordCommand::class, RecordCommand::class);

                foreach ($this->schedules as $schedule) {
                    $command->addResourceTag(RecurringCommandPass::TAG, $schedule);
                }

                $container->setAlias('test.turn', RecurringTurnInterface::class)->setPublic(true);
                $container->setAlias('test.catalog', RecurringCommandCatalog::class)->setPublic(true);
            },
        );

        foreach ($services as $id => $service) {
            $container->set($id, $service);
        }

        return $container;
    }
}
