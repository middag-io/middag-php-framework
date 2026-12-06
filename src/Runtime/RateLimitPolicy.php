<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * The global per-client rate limit of the standalone composition (FW-025,
 * Rate limiter): a `symfony/rate-limiter` sliding window, 120 requests per
 * minute by default.
 *
 * @api
 */
final readonly class RateLimitPolicy
{
    /**
     * @param string $interval a relative date string, as `symfony/rate-limiter` reads it (`1 minute`)
     *
     * @throws InvalidArgumentException for a limit below 1 or an interval that is not a positive duration
     */
    public function __construct(
        public int $limit = 120,
        public string $interval = '1 minute',
    ) {
        if ($limit < 1) {
            throw new InvalidArgumentException('The rate limit must allow at least one request.');
        }

        try {
            $duration = DateInterval::createFromDateString($interval);
        } catch (Throwable) {
            $duration = false;
        }

        if (!$duration instanceof DateInterval || (new DateTimeImmutable('@0'))->add($duration)->getTimestamp() <= 0) {
            throw new InvalidArgumentException(sprintf('The rate limit interval "%s" is not a positive duration.', $this->interval));
        }
    }

    /**
     * @return array{limit: int, interval: string}
     */
    public function toArray(): array
    {
        return ['limit' => $this->limit, 'interval' => $this->interval];
    }
}
