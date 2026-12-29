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
use Middag\Framework\Bus\Schedule\PlaceHourTrigger;
use Middag\Framework\Bus\Schedule\ScheduleTurns;
use Middag\Framework\Bus\Transport\ScheduleTransport;
use Middag\Framework\Bus\Transport\ScheduleTransportFactory;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use stdClass;
use Stringable;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Lock\Store\PdoStore;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Component\Scheduler\Schedule;

/**
 * One run of each schedule at a time, and one run after the time lost, with two
 * processes that share a lock store and a cache (FW-008, Scheduler).
 *
 * @internal
 */
#[CoversClass(ScheduleTransport::class)]
#[CoversClass(ScheduleTransportFactory::class)]
#[CoversClass(ScheduleTurns::class)]
final class ScheduleTransportTest extends TestCase
{
    private PdoStore $locks;

    private ArrayAdapter $state;

    private MockClock $clock;

    /** @var list<string> */
    private array $notices = [];

    protected function setUp(): void
    {
        $this->locks = $this->store();
        $this->state = new ArrayAdapter();
        $this->clock = new MockClock('2026-05-01T00:00Z', 'UTC');
        $this->notices = [];
    }

    #[Test]
    public function aClockThatIsLateStillRunsTheTimeThatWasDue(): void
    {
        $process = $this->process('0 3 * * *');
        $this->tick($process);

        self::assertSame(['2026-05-01T03:00'], $this->tick($process, '2026-05-01T03:07Z'));
    }

    #[Test]
    public function fourDaysOffGiveOneRunAndNotFour(): void
    {
        $this->tick($this->process('0 3 * * *'));
        // That process ended, and its locks with it.
        $this->locks = $this->store();
        $again = $this->process('0 3 * * *');

        self::assertSame(['2026-05-05T03:00'], $this->tick($again, '2026-05-05T10:00Z'));
        self::assertSame([], $this->tick($again, '2026-05-05T10:02Z'));
        self::assertSame(['2026-05-06T03:00'], $this->tick($again, '2026-05-06T03:00Z'));
        self::assertSame([], $this->notices, 'time lost with no worker is not a run that was skipped');
    }

    #[Test]
    public function twoProcessesInTheSameMinuteGiveOneRun(): void
    {
        $one = $this->process('0 3 * * *');
        $two = $this->process('0 3 * * *');
        $this->tick($one);
        $this->tick($two);

        self::assertSame(['2026-05-01T03:00'], [...$this->tick($one, '2026-05-01T03:00Z'), ...$this->tick($two), ...$this->tick($one)]);
    }

    #[Test]
    public function onlyOneProcessSaysWhatIsDue(): void
    {
        $one = $this->process('*/15 * * * *');
        $two = $this->process('*/15 * * * *');
        $this->tick($one);
        $seen = null;

        $this->tick($one, '2026-05-01T00:15Z', function () use ($two, &$seen): void {
            $seen = $this->tick($two);
        });

        self::assertSame([], $seen);
        self::assertSame([], $this->notices, 'the second one waits, and skips nothing');
    }

    #[Test]
    public function aSecondProcessThatTakesOverDoesNotRunWhatTheFirstStillRuns(): void
    {
        $one = $this->process('*/15 * * * *');
        // The checkpoint of the first does not stop it, as after a run that
        // lasted longer than that lock.
        $two = $this->transport((new Schedule())
            ->add(PlaceHourTrigger::cron('*/15 * * * *', new stdClass(), 'UTC'))
            ->lock((new LockFactory(new InMemoryStore()))->createLock('another')));
        $this->tick($one);

        $seen = null;
        $this->tick($one, '2026-05-01T00:15Z', function () use ($two, &$seen): void {
            $seen = $this->tick($two, '2026-05-01T00:31Z');
        });

        self::assertSame([], $seen);
        self::assertNotSame([], $this->notices);
    }

    #[Test]
    public function whatWasSkippedIsNotRunLaterInALine(): void
    {
        $process = $this->process('*/15 * * * *');
        $this->tick($process);

        self::assertSame(['2026-05-01T00:15'], $this->tick($process, '2026-05-01T00:15Z', fn () => $this->clock->modify('2026-05-01T00:46Z')));
        self::assertSame([], $this->tick($process, '2026-05-01T00:47Z'));
        self::assertCount(1, $this->notices);
        self::assertSame(['2026-05-01T01:00'], $this->tick($process, '2026-05-01T01:00Z'));
    }

    #[Test]
    public function aProcessThatStartsAfterALongRunDoesNotRunWhatItCovered(): void
    {
        $one = $this->process('*/15 * * * *');
        $this->tick($one);

        foreach ($one->get() as $_) {
            self::fail('nothing is due yet');
        }

        $this->clock->modify('2026-05-01T00:15Z');

        foreach ($one->get() as $envelope) {
            $this->clock->modify('2026-05-01T00:46Z');

            // The process stops as soon as this run ends.
            $one->ack($envelope);
        }

        // The process ended, and its locks with it.
        $this->locks = $this->store();

        self::assertSame([], $this->tick($this->process('*/15 * * * *'), '2026-05-01T00:47Z'));
    }

    #[Test]
    public function aRunThatEndsWithAnErrorGivesTheTurnBack(): void
    {
        $process = $this->process('*/15 * * * *');
        $this->tick($process);
        $this->clock->modify('2026-05-01T00:15Z');

        foreach ($process->get() as $envelope) {
            $process->reject($envelope);
        }

        self::assertSame(['2026-05-01T00:30'], $this->tick($process, '2026-05-01T00:30Z'));
    }

    #[Test]
    public function theTurnLastsAnHourAndMoreWhenTheWorkAsks(): void
    {
        $turns = $this->turns();
        self::assertTrue($turns->take('a'));
        self::assertFalse($this->turns()->take('a'));

        $held = (fn (): array => $this->held)->call($turns);
        self::assertEqualsWithDelta(3600, $held['a']->getRemainingLifetime(), 1);

        $turns->extend('a', 7200);
        $turns->extend('a', 60);
        self::assertEqualsWithDelta(7200, $held['a']->getRemainingLifetime(), 1, 'it never gets shorter');

        $turns->release('a');
        self::assertTrue($this->turns()->take('a'));
    }

    #[Test]
    public function twoApplicationsThatShareAStoreDoNotShareATurn(): void
    {
        self::assertTrue($this->turns('one')->take('a') && $this->turns('two')->take('a'));
    }

    #[Test]
    public function aScheduleThatHasItsOwnLockAndStateKeepsThem(): void
    {
        $lock = (new LockFactory(new InMemoryStore()))->createLock('mine');
        $state = new ArrayAdapter();
        $schedule = (new Schedule())->add(PlaceHourTrigger::cron('0 3 * * *', new stdClass(), 'UTC'))->lock($lock)->stateful($state);

        $this->tick($this->transport($schedule));

        self::assertSame($lock, $schedule->getLock());
        self::assertSame($state, $schedule->getState());
        self::assertTrue($schedule->shouldProcessOnlyLastMissedRun());
    }

    /**
     * @param null|Closure(): void $work
     *
     * @return list<string> the times that ran
     */
    private function tick(ScheduleTransport $process, ?string $at = null, ?Closure $work = null): array
    {
        if ($at !== null) {
            $this->clock->modify($at);
        }

        $ran = [];

        // As a worker does: it reads, runs, answers, and reads again until there is nothing.
        while ([] !== $envelopes = [...$process->get()]) {
            self::assertCount(1, $envelopes);
            $ran[] = (string) $envelopes[0]->last(ScheduledStamp::class)?->messageContext->triggeredAt->format('Y-m-d\TH:i');

            if ($work instanceof Closure) {
                $work();
            }

            $process->ack($envelopes[0]);
        }

        return $ran;
    }

    private function process(string $cron): ScheduleTransport
    {
        return $this->transport((new Schedule())->add(PlaceHourTrigger::cron($cron, new stdClass(), 'UTC')));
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

    private function turns(string $application = 'app'): ScheduleTurns
    {
        return new ScheduleTurns(new LockFactory($this->locks), $this->state, $this->clock, $application);
    }

    private function store(): PdoStore
    {
        return new PdoStore(new PDO('sqlite::memory:'));
    }
}
