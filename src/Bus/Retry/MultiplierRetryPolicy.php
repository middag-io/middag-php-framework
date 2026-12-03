<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Retry;

use InvalidArgumentException;
use Throwable;

/**
 * Default OSS retry policy: exponential backoff by a fixed multiplier, with an
 * optional cap on the delay and optional jitter. It follows symfony/messenger's
 * `MultiplierRetryStrategy`, adapted to the {@see AttemptableInterface} item.
 *
 * Defaults match the Symfony framework's `retry_strategy` defaults: a 1000 ms
 * base delay, a multiplier of 2 and no cap.
 *
 * An item is retryable while `getAttempts() < getMaxAttempts()`. The limit
 * comes from the item (a queue row usually carries it as a column), not from a
 * `max_retries` setting on the policy: an item with `getMaxAttempts() = 4`
 * allows Symfony's default of 3 retries after the first attempt.
 *
 * The uncapped delay is `delayMilliseconds * multiplier^(attempts-1)`, where
 * `attempts` counts the attempt that just failed: 1000, 2000, 4000 ms with the
 * defaults, the sequence Symfony gives for retries 1, 2 and 3. An attempts
 * count below 1 is treated as 1, so the backoff starts at the base delay.
 *
 * Differences from Symfony that are kept on purpose:
 *  - the jitter is "full jitter": the delay is drawn uniformly from
 *    [0, capped delay] instead of Symfony's +/-10% around it (see
 *    {@see self::getWaitingTime()}); pass `jitter: false` for the exact
 *    backoff;
 *  - the cap applies before the jitter, so a jittered delay never exceeds it.
 *
 * @api
 */
final readonly class MultiplierRetryPolicy implements RetryPolicyInterface
{
    /**
     * @param int   $delayMilliseconds    base delay, also the delay before the first retry
     * @param float $multiplier           factor applied to the delay on each further attempt; at least 1
     * @param int   $maxDelayMilliseconds maximum delay; 0 means no maximum, as in Symfony
     * @param bool  $jitter               draw the delay uniformly from [0, capped delay]
     */
    public function __construct(
        private int $delayMilliseconds = 1000,
        private float $multiplier = 2.0,
        private int $maxDelayMilliseconds = 0,
        private bool $jitter = true,
    ) {
        if ($delayMilliseconds < 0) {
            throw new InvalidArgumentException('delayMilliseconds must not be negative.');
        }
        if ($multiplier < 1.0) {
            throw new InvalidArgumentException('multiplier must be greater than or equal to 1.');
        }
        if ($maxDelayMilliseconds < 0) {
            throw new InvalidArgumentException('maxDelayMilliseconds must not be negative.');
        }
    }

    public function isRetryable(AttemptableInterface $item, ?Throwable $e = null): bool
    {
        return $item->getAttempts() < $item->getMaxAttempts();
    }

    public function getWaitingTime(AttemptableInterface $item, ?Throwable $e = null): int
    {
        $capped = $this->cappedDelayMs($item->getAttempts());

        if (!$this->jitter) {
            return $capped;
        }

        // "Full jitter" (AWS Architecture Blog, "Exponential Backoff And
        // Jitter"): sample uniformly from [0, capped] instead of adding a
        // smaller jitter on top of the full backoff ("equal jitter"). Full
        // jitter spreads retries the most across the window, which is what
        // actually breaks up a thundering herd of workers that all failed at
        // the same instant — the property we want for a shared retry policy.
        return random_int(0, $capped);
    }

    private function cappedDelayMs(int $attempts): int
    {
        $exponent = max(1, $attempts) - 1;
        $delay = $this->delayMilliseconds * ($this->multiplier ** $exponent);

        if ($this->maxDelayMilliseconds !== 0) {
            $delay = min($delay, (float) $this->maxDelayMilliseconds);
        }

        // Without a cap the float can outgrow an int (or reach INF).
        if ($delay >= (float) PHP_INT_MAX) {
            return PHP_INT_MAX;
        }

        return (int) ceil($delay);
    }
}
