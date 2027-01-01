<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Cache\Internal;

use InvalidArgumentException;
use Middag\Framework\Cache\CacheBindings;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

use function array_key_exists;
use function count;

/**
 * The pause of a pool that failed, and what could not be cleared meanwhile.
 *
 * The other processes of the server read in a {@see FailureMark} that the pool
 * failed, and do not ask it for a value. They still ask it to clear one: the
 * pool may be back, and nobody else knows what they had to clear. What could not
 * be cleared lives in the memory of the process.
 *
 * A pool that answers and refuses one clearing, as when another connection holds
 * the row, does not pause. That clearing is tried again after the same time, by a
 * write or another clearing and never by a reading, because it may wait for the
 * row. One that is refused again ends the round, so each round waits once. A
 * process that only reads never tries again, and the old value stays there until it
 * expires. The first reading after a pause may wait for such a row, because what was
 * cleared during the pause is cleared before it.
 *
 * @internal
 */
final class FailurePause
{
    /** With more than this to clear again, in each of the two lists, the rest ends by its own lifetime. */
    private const int MISSED_LIMIT = 10_000;

    /** Until when, because the pool failed here. */
    private ?float $until = null;

    /** Until when, because another process said so. */
    private float $marked = 0.0;

    private float $nextLook = 0.0;

    private bool $refused = false;

    /** @var array<string, callable(): bool> */
    private array $missed = [];

    /** @var array<string, callable(): bool> */
    private array $refusals = [];

    private float $nextRound = 0.0;

    /**
     * @param int              $seconds how long a pool that failed is not asked; 0 for no pause
     * @param null|FailureMark $mark    what tells the other processes; null when nobody is told
     *
     * @throws InvalidArgumentException when the seconds are negative
     */
    public function __construct(
        private readonly int $seconds = CacheBindings::DEFAULT_FAILURE_PAUSE,
        private readonly ClockInterface $clock = new NativeClock(),
        private readonly ?FailureMark $mark = null,
    ) {
        if ($seconds < 0) {
            throw new InvalidArgumentException('The pause after a failure of the cache is a number of seconds, 0 or more.');
        }
    }

    /**
     * The pool failed: it is not asked for a while.
     */
    public function failed(): void
    {
        $isNew = !$this->hasFailedHere();
        $this->until = $this->now() + $this->seconds;

        if ($isNew && $this->seconds > 0) {
            $this->mark?->write($this->until);
        }
    }

    /**
     * The pool did not keep a value. It may be off, or only full.
     */
    public function refused(): void
    {
        $this->refused = true;
    }

    /**
     * Whether a value was refused since the last call.
     */
    public function wasRefused(): bool
    {
        $refused = $this->refused;
        $this->refused = false;

        return $refused;
    }

    /**
     * Whether the pool is not to be asked for a value, because it failed here or
     * in another process.
     */
    public function isPaused(): bool
    {
        return $this->hasFailedHere() || $this->isMarked();
    }

    /**
     * Whether the pool failed in this process, a short time ago.
     */
    public function hasFailedHere(): bool
    {
        if ($this->until !== null && $this->now() >= $this->until) {
            $this->until = null;
        }

        return $this->until !== null;
    }

    /**
     * Keep a clearing that the pool did not do, for when it comes back.
     *
     * @param string           $id   the same clearing has the same id
     * @param callable(): bool $work
     */
    public function keep(string $id, callable $work): void
    {
        if (count($this->missed) < self::MISSED_LIMIT || array_key_exists($id, $this->missed)) {
            $this->missed[$id] = $work;
        }
    }

    /**
     * Whether the pool may be asked for a value now.
     */
    public function isOver(): bool
    {
        return !$this->isPaused() && $this->mayClear();
    }

    /**
     * Whether the pool may be asked to clear something now. After a pause, what
     * could not be cleared is cleared first, so an old value does not come back
     * with it.
     */
    public function mayClear(): bool
    {
        if ($this->hasFailedHere()) {
            return false;
        }

        foreach ($this->missed as $id => $work) {
            unset($this->missed[$id]);
            $cleared = $work();

            if ($this->hasFailedHere()) {
                $this->missed[$id] = $work;

                return false;
            }

            if (!$cleared) {
                $this->keepRefused($id, $work);
            }
        }

        return true;
    }

    /**
     * Keep a clearing that the pool refused while it answers.
     *
     * @param string           $id   the same clearing has the same id
     * @param callable(): bool $work
     */
    public function keepRefused(string $id, callable $work): void
    {
        if ($this->refusals === []) {
            $this->endTheRound();
        }

        if (count($this->refusals) < self::MISSED_LIMIT || array_key_exists($id, $this->refusals)) {
            $this->refusals[$id] = $work;
        }
    }

    /**
     * What was refused is not to be cleared any more: there is a new value, or it
     * is being cleared now.
     */
    public function dropRefused(string $id): void
    {
        unset($this->refusals[$id]);
    }

    /**
     * Try again what was refused, when it is time.
     */
    public function tryRefused(): void
    {
        if ($this->refusals === [] || $this->now() < $this->nextRound) {
            return;
        }

        foreach ($this->refusals as $id => $work) {
            if ($this->hasFailedHere()) {
                return;
            }

            unset($this->refusals[$id]);

            if (!$work()) {
                // To the end of the list, so it does not keep the others waiting for ever.
                $this->refusals[$id] = $work;
                $this->endTheRound();

                return;
            }
        }
    }

    private function endTheRound(): void
    {
        $this->nextRound = $this->now() + ($this->seconds > 0 ? $this->seconds : CacheBindings::DEFAULT_FAILURE_PAUSE);
    }

    /**
     * The mark is read once in each pause, so a process that lives long sees it
     * too. A time that no pause of this length gives is not one.
     */
    private function isMarked(): bool
    {
        if (!$this->mark instanceof FailureMark || $this->seconds === 0) {
            return false;
        }

        $now = $this->now();

        if ($now >= $this->nextLook) {
            $this->nextLook = $now + $this->seconds;
            $until = $this->mark->read() ?? 0.0;
            $this->marked = $until <= $this->nextLook ? $until : 0.0;
        }

        return $now < $this->marked;
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
