<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Worker;

use InvalidArgumentException;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Throwable;

/**
 * The strategy of a transport that names no wait of its own: a list of waits,
 * where the last one repeats, and a random part that is only added. Symfony's
 * {@see MultiplierRetryStrategy} cannot give these three from one multiplier.
 *
 * @internal built from {@see TransportOptions}
 */
final readonly class ListedWaitsRetryStrategy implements RetryStrategyInterface
{
    /**
     * @param list<int> $waits      in milliseconds, one for each new attempt
     * @param int       $maxRetries how many attempts come after the first
     * @param float     $jitter     the random part added to a wait, at most, from 0 to 1
     */
    public function __construct(
        private array $waits = TransportOptions::RETRY_WAITS,
        private int $maxRetries = 3,
        private float $jitter = TransportOptions::RETRY_WAITS_JITTER,
    ) {
        if ($waits === [] || min($waits) < 0) {
            throw new InvalidArgumentException('The waits between tries are a list of at least one number of milliseconds, zero or more.');
        }

        if ($jitter < 0 || $jitter > 1) {
            throw new InvalidArgumentException(sprintf('Jitter must be between 0 and 1: "%s" given.', $jitter));
        }
    }

    public function isRetryable(Envelope $message, ?Throwable $throwable = null): bool
    {
        return RedeliveryStamp::getRetryCountFromEnvelope($message) < $this->maxRetries;
    }

    public function getWaitingTime(Envelope $message, ?Throwable $throwable = null): int
    {
        $wait = $this->waits[min(RedeliveryStamp::getRetryCountFromEnvelope($message), count($this->waits) - 1)];

        return $wait + random_int(0, (int) ($wait * $this->jitter));
    }
}
