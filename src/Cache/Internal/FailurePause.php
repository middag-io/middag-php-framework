<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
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
 * It lives in the memory of the process: another process finds the failure on
 * its own, and does not know what this one could not clear.
 *
 * @internal
 */
final class FailurePause
{
    /** With more than this to clear again, the rest ends by its own lifetime. */
    private const int MISSED_LIMIT = 10_000;

    private ?float $until = null;

    private bool $refused = false;

    /** @var array<string, callable(): bool> */
    private array $missed = [];

    /**
     * @param int $seconds how long a pool that failed is not asked; 0 for no pause
     *
     * @throws InvalidArgumentException when the seconds are negative
     */
    public function __construct(
        private readonly int $seconds = CacheBindings::DEFAULT_FAILURE_PAUSE,
        private readonly ClockInterface $clock = new NativeClock(),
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
        $this->until = $this->now() + $this->seconds;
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

    public function isPaused(): bool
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
     * Whether the pool may be asked now. After a pause, what could not be
     * cleared is cleared first, so an old value does not come back with it.
     */
    public function isOver(): bool
    {
        if ($this->isPaused()) {
            return false;
        }

        foreach ($this->missed as $id => $work) {
            unset($this->missed[$id]);
            $work();

            if ($this->isPaused()) {
                $this->missed[$id] = $work;

                return false;
            }
        }

        return true;
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
