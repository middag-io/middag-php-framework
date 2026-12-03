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

use Middag\Framework\Bus\Command\CommandWorker;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * The retry state of an envelope that carries no {@see AttemptStamp}, read
 * from its {@see RedeliveryStamp}s, so a {@see RetryPolicyInterface} can
 * classify it like a queue row.
 *
 * `getAttempts()` counts the attempt that just failed (retries so far + 1),
 * and `getMaxAttempts()` allows {@see self::MAX_RETRIES} retries after the
 * first attempt, Symfony's default `max_retries`.
 *
 * Used by {@see CommandWorker}.
 *
 * @internal
 */
final readonly class RedeliveryAttempt implements AttemptableInterface
{
    /** Symfony's default `retry_strategy.max_retries`. */
    public const int MAX_RETRIES = 3;

    private function __construct(private int $retries) {}

    public static function fromEnvelope(Envelope $envelope): self
    {
        return new self(RedeliveryStamp::getRetryCountFromEnvelope($envelope));
    }

    /**
     * Retries already made before the attempt that just failed.
     */
    public function getRetries(): int
    {
        return $this->retries;
    }

    public function getAttempts(): int
    {
        return $this->retries + 1;
    }

    public function getMaxAttempts(): int
    {
        return self::MAX_RETRIES + 1;
    }

    public function getAvailableAt(): ?int
    {
        return null;
    }
}
