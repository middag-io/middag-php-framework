<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Transport;

use Closure;
use Generator;
use Middag\Framework\Bus\Schedule\PlaceHourTrigger;
use Middag\Framework\Bus\Schedule\ScheduleTurns;
use Middag\Framework\Bus\Transport\ScheduleTransport;
use Middag\Framework\Bus\Transport\ScheduleTransportFactory;
use Middag\Framework\Bus\Worker\StopWorkerWhenIdleListener;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use stdClass;
use Stringable;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Lock\Store\PdoStore;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\Trigger\CallbackMessageProvider;
use Throwable;

/**
 * The turn of a schedule under the real worker of Symfony, whose way of reading
 * a transport is not the same in symfony/messenger 7.4 and 8 (FW-008, Scheduler).
 *
 * @internal
 */
#[CoversClass(ScheduleTransport::class)]
#[CoversClass(ScheduleTurns::class)]
final class ScheduleTurnOnTheWorkerTest extends TestCase
{
    private PersistingStoreInterface $locks;

    private PDO $database;

    private ArrayAdapter $state;

    private MockClock $clock;

    /** @var list<string> */
    private array $notices = [];

    /** @var list<string> what ran, by the name of the task */
    private array $ran = [];

    protected function setUp(): void
    {
        $this->database = new PDO('sqlite::memory:');
        $this->locks = new PdoStore($this->database);
        $this->state = new ArrayAdapter();
        $this->clock = new MockClock('2026-05-01T00:00Z', 'UTC');
    }

    #[Test]
    public function aRunHasTheTurnUntilTheWorkEnds(): void
    {
        $one = $this->process('a');
        $two = $this->process('a');
        $this->work($one);
        $this->clock->modify('2026-05-01T00:15Z');
        $byHand = null;

        $this->work($one, function () use ($two, &$byHand): void {
            $this->clock->modify('2026-05-01T00:31Z');
            $this->work($two);
            $byHand = $this->turns()->take($this->schedule());
        });

        self::assertSame(['a'], $this->ran);
        self::assertFalse($byHand, 'Nobody runs it over the run that did not end.');
        self::assertNotSame([], $this->notices);
        self::assertTrue($this->turns()->take($this->schedule()), 'The turn came back at the end.');
    }

    #[Test]
    public function aRunThatFailsGivesTheTurnBack(): void
    {
        $process = $this->process('a');
        $this->work($process);
        $this->clock->modify('2026-05-01T00:15Z');

        $this->work($process, static fn (): never => throw new RuntimeException('failed'));

        self::assertSame(['a'], $this->ran);
        self::assertTrue($this->turns()->take($this->schedule()));
    }

    #[Test]
    public function aWorkerThatStopsWithAnErrorGivesTheTurnBack(): void
    {
        $process = $this->process('a');
        $this->work($process);
        $this->clock->modify('2026-05-01T00:15Z');
        $events = new EventDispatcher();
        $events->addListener(WorkerMessageHandledEvent::class, static fn (): never => throw new RuntimeException('the listener failed'));

        try {
            $this->work($process, events: $events);
            self::fail('The worker went on.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('the listener failed', $runtimeException->getMessage());
        }

        self::assertTrue($this->turns()->take($this->schedule()));
    }

    /**
     * The turn is of the work that began, and what the worker did not begin is
     * still due for the next one.
     */
    #[Test]
    public function aWorkerThatStopsLosesNoneOfTheOthersThatAreDue(): void
    {
        $this->work($this->process('a', 'b', 'c'));
        $this->locks = new PdoStore(new PDO('sqlite::memory:'));
        $this->clock->modify('2026-05-01T00:15Z');
        $events = new EventDispatcher();
        $events->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $this->work($this->process('a', 'b', 'c'), events: $events);
        self::assertCount(1, $this->ran);

        // That process ended, and its locks with it.
        $this->locks = new PdoStore(new PDO('sqlite::memory:'));
        $this->work($this->process('a', 'b', 'c'));

        sort($this->ran);
        self::assertSame(['a', 'b', 'c'], $this->ran);
        self::assertSame([], $this->notices);
    }

    #[Test]
    public function aTaskThatGivesMoreThanOneMessageRunsThemAll(): void
    {
        $process = $this->transport((new Schedule())->add(RecurringMessage::trigger(
            PlaceHourTrigger::cron('*/15 * * * *', new stdClass(), 'UTC')->getTrigger(),
            new CallbackMessageProvider(fn (): array => [$this->message('first'), $this->message('second')], 'both'),
        )));
        $this->work($process);
        $this->clock->modify('2026-05-01T00:15Z');
        $this->work($process);
        $this->work($process);

        self::assertSame(['first', 'second'], $this->ran);
        self::assertSame([], $this->notices);
    }

    #[Test]
    public function aLongRunKeepsTheTurnAtEachAlarm(): void
    {
        $process = $this->process('a');
        $this->work($process);
        $this->clock->modify('2026-05-01T00:15Z');
        $left = [];

        $this->work($process, function (Worker $worker) use ($process, &$left): void {
            $turns = (fn (): ?ScheduleTurns => $this->turns)->call($process);
            self::assertInstanceOf(ScheduleTurns::class, $turns);
            $lock = (fn (): LockInterface => array_values($this->held)[0])->call($turns);

            foreach ([60, 7200] as $seconds) {
                // Almost at the end of the turn, the alarm says the seconds until the next one.
                $lock->refresh(30);
                $worker->keepalive($seconds);
                $left[] = $lock->getRemainingLifetime();
            }
        });

        self::assertEqualsWithDelta(3600, $left[0], 2);
        self::assertEqualsWithDelta(7200, $left[1], 2);
    }

    /**
     * A worker of symfony/messenger 8 closes the transport, and one of 7.4 only
     * leaves the reading.
     */
    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function aRunWithNoAnswerGivesTheTurnBackWhenTheWorkerLeaves(bool $closes): void
    {
        $process = $this->process('a');
        $this->work($process);
        $this->clock->modify('2026-05-01T00:15Z');

        $read = function () use ($process, $closes): void {
            $reading = $process->get();
            self::assertInstanceOf(Generator::class, $reading);
            self::assertTrue($reading->valid());
            self::assertSame(1, (int) $this->database->query('SELECT COUNT(*) FROM lock_keys')->fetchColumn(), 'The run has the turn.');

            if ($closes) {
                $process->close();
            }
        };
        $read();

        self::assertTrue($this->turns()->take($this->schedule()));
    }

    /** The process that had the turn past its time asks for it again. */
    #[Test]
    public function aTurnPastItsTimeDoesNotHoldItsOwnProcess(): void
    {
        $turns = $this->turns();
        self::assertTrue($turns->take($this->schedule()));
        self::assertFalse($turns->take($this->schedule()));

        $lock = (fn (): LockInterface => array_values($this->held)[0])->call($turns);
        (function (): void {
            $this->key->resetLifetime();
            $this->key->reduceLifetime(-1);
        })->call($lock);
        $this->database->exec('UPDATE lock_keys SET key_expiration = 1');

        self::assertTrue($turns->take($this->schedule()));
    }

    /**
     * A store that does not see the death of a process ends the turn by its time.
     */
    #[Test]
    public function aTurnThatNobodyGaveBackEndsByItsTime(): void
    {
        $dead = $this->turns();
        self::assertTrue($dead->take($this->schedule()));
        self::assertFalse($this->turns()->take($this->schedule()));

        $this->database->exec('UPDATE lock_keys SET key_expiration = 1');

        $next = $this->turns();
        self::assertTrue($next->take($this->schedule()));

        // The one that was given for dead comes back, and does not end the run of the other.
        $dead->release($this->schedule());
        self::assertFalse($this->turns()->take($this->schedule()));
    }

    /**
     * A store that sees it, such as the one on files, gives the turn back at once.
     */
    #[Test]
    public function theTurnOfAProcessThatDiedComesBack(): void
    {
        if (!\function_exists('posix_kill')) {
            self::markTestSkipped('It needs ext-posix, to kill a process.');
        }

        $folder = sys_get_temp_dir() . '/middag-turn-' . bin2hex(random_bytes(4));
        mkdir($folder);
        $process = proc_open([\PHP_BINARY, __DIR__ . '/Support/run_that_does_not_end.php', $folder], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);

        try {
            self::assertSame("the work began\n", fgets($pipes[1]), 'The process did not begin the work.');
            $this->locks = new FlockStore($folder);
            self::assertFalse($this->turns()->take('task'));

            posix_kill(proc_get_status($process)['pid'], \SIGKILL);
            proc_close($process);

            self::assertTrue($this->turns()->take('task'));
        } finally {
            if (\is_resource($process)) {
                proc_terminate($process, \SIGKILL);
            }

            (new Filesystem())->remove($folder);
        }
    }

    /**
     * One run of a worker, until it has nothing to do.
     *
     * @param null|Closure(Worker): void $work
     *
     * @throws Throwable
     */
    private function work(ScheduleTransport $transport, ?Closure $work = null, EventDispatcher $events = new EventDispatcher()): void
    {
        $worker = null;
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([stdClass::class => [
            function (stdClass $message) use ($work, &$worker): void {
                $this->ran[] = $message->name;
                \assert($worker instanceof Worker);

                if ($work instanceof Closure) {
                    $work($worker);
                }
            },
        ]]))]);
        $events->addSubscriber(new StopWorkerWhenIdleListener());
        $worker = new Worker(['scheduler_default' => $transport], $bus, $events, null, null, $this->clock);
        $worker->run();
    }

    private function process(string ...$names): ScheduleTransport
    {
        $schedule = new Schedule();

        foreach ($names as $name) {
            $schedule->add(PlaceHourTrigger::cron('*/15 * * * *', $this->message($name), 'UTC'));
        }

        // The lock of who says what is due ends before a long run does.
        return $this->transport($schedule->lock((new LockFactory(new InMemoryStore()))->createLock('checkpoint')));
    }

    private function message(string $name): stdClass
    {
        $message = new stdClass();
        $message->name = $name;

        return $message;
    }

    private function transport(Schedule $schedule): ScheduleTransport
    {
        $logger = new class($this->notices) extends AbstractLogger {
            /** @param list<string> $notices */
            public function __construct(private array &$notices) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->notices[] = (string) $message;
            }
        };

        return (new ScheduleTransportFactory(new ServiceLocator(['default' => static fn (): Schedule => $schedule]), $this->clock, $this->turns(), $logger))
            ->createTransport('schedule://default', [], new PhpSerializer());
    }

    /**
     * The name of the turn of the task `a`.
     */
    private function schedule(): string
    {
        return 'default.' . PlaceHourTrigger::cron('*/15 * * * *', $this->message('a'), 'UTC')->getId();
    }

    private function turns(): ScheduleTurns
    {
        return new ScheduleTurns(new LockFactory($this->locks), $this->state, $this->clock, 'app');
    }
}
