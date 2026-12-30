<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Schedule;

use Closure;
use DateTimeImmutable;
use Middag\Framework\Bus\Contract\RecurringTurnInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The turn of each schedule, and when its last run ended (FW-008, Scheduler).
 *
 * The turn belongs to the process that runs. It ends with the run, with the
 * process when the store sees it die, and after {@see self::SECONDS} in any
 * case, so a process that died does not stop a schedule for ever.
 *
 * @internal
 */
final class ScheduleTurns implements RecurringTurnInterface
{
    /** The longest turn. A run that needs more asks for it with `DeliveryTimeInterface`. */
    public const float SECONDS = 3600.0;

    private const int STATE_SECONDS = 5 * 365 * 86_400;

    /** @var array<string, LockInterface> the turns of this process */
    private array $held = [];

    /**
     * @param string $application separates two applications that share a store
     */
    public function __construct(
        private readonly LockFactory $locks,
        private readonly CacheInterface $state,
        private readonly ClockInterface $clock,
        private readonly string $application,
    ) {}

    public function run(RecurringCommandDeclaration $declaration, Closure $work): bool
    {
        if (!$this->take($declaration->id())) {
            return false;
        }

        try {
            $work();
        } catch (TurnWithoutRun $nothing) {
            $this->forgo($declaration->id());

            throw $nothing;
        } finally {
            $this->release($declaration->id());
        }

        return true;
    }

    /**
     * Whether this process has the turn now; false while another run has it.
     */
    public function take(string $schedule): bool
    {
        if (isset($this->held[$schedule])) {
            if (!$this->held[$schedule]->isExpired()) {
                return false;
            }

            unset($this->held[$schedule]);
        }

        $lock = $this->locks->createLock($this->name($schedule), self::SECONDS);

        if (!$lock->acquire()) {
            return false;
        }

        $this->held[$schedule] = $lock;

        return true;
    }

    /**
     * Ends the turn, and remembers when the run ended.
     */
    public function release(string $schedule): void
    {
        $lock = $this->held[$schedule] ?? null;

        if ($lock === null) {
            return;
        }

        unset($this->held[$schedule]);

        try {
            $this->remember($schedule, $this->clock->now());
        } finally {
            $lock->release();
        }
    }

    /**
     * Gives the turn back with no run.
     */
    public function forgo(string $schedule): void
    {
        $lock = $this->held[$schedule] ?? null;
        unset($this->held[$schedule]);
        $lock?->release();
    }

    /**
     * The turn lasts at least `$seconds` from now. It never gets shorter.
     */
    public function extend(string $schedule, float $seconds): void
    {
        $lock = $this->held[$schedule] ?? null;

        if ($lock !== null && ($lock->getRemainingLifetime() ?? INF) < $seconds) {
            $lock->refresh($seconds);
        }
    }

    /**
     * Whether a run of the schedule ended at `$due` or later: that time passed
     * while the run was going on, and is not run afterwards.
     */
    public function covered(string $schedule, DateTimeImmutable $due): bool
    {
        $ended = $this->endOfTheLastRun($schedule);

        return $ended !== null && (float) $due->format('U.u') <= (float) $ended;
    }

    /**
     * The lock of Symfony's own checkpoint: one process at a time says what is due.
     */
    public function checkpoint(string $name): LockInterface
    {
        return $this->locks->createLock($this->name('checkpoint.' . $name));
    }

    public function state(): CacheInterface
    {
        return $this->state;
    }

    private function endOfTheLastRun(string $schedule, ?string $none = null): ?string
    {
        return $this->state->get($this->name($schedule), static function (ItemInterface $item, bool &$save) use ($none): ?string {
            $save = false;

            return $none;
        });
    }

    private function remember(string $schedule, DateTimeImmutable $ended): void
    {
        $value = $ended->format('U.u');

        $this->state->get($this->name($schedule), static function (ItemInterface $item) use ($value): string {
            $item->expiresAfter(self::STATE_SECONDS);

            return $value;
        }, INF);
    }

    private function name(string $schedule): string
    {
        return 'schedule_' . hash('xxh128', $this->application . "\n" . $schedule);
    }
}
