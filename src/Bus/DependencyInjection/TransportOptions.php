<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\DependencyInjection;

use Middag\Framework\Bus\Worker\ListedWaitsRetryStrategy;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;

/**
 * One transport of {@see MessengerOptions}.
 *
 * `$retryStrategy` is the id of a service that implements
 * `RetryStrategyInterface`, or an array of options. With no wait in it, or with
 * null, the waits between tries are {@see self::RETRY_WAITS}: 30 seconds, 2
 * minutes and 10 minutes, the last one repeated, each with a random part of at
 * most one fifth (`jitter`), and `max_retries` is 3. A failure transport waits
 * 30 seconds each time.
 *
 * An array that names `delay`, `multiplier` or `max_delay` fills a
 * `MultiplierRetryStrategy`, with Symfony's defaults for the missing keys:
 * `max_retries` (3), `delay` (1000 ms), `multiplier` (2), `max_delay` (0, no
 * maximum) and `jitter` (0.1).
 *
 * @api
 */
final readonly class TransportOptions
{
    public const string DEFAULT_SERIALIZER = 'messenger.default_serializer';

    /**
     * The waits before each new attempt, in milliseconds. The last one repeats.
     */
    public const array RETRY_WAITS = [30_000, 120_000, 600_000];

    /**
     * The random part added to each of them, at most: one fifth of the wait.
     */
    public const float RETRY_WAITS_JITTER = 0.2;

    /**
     * What completes an array that names a wait: FrameworkBundle's default of
     * `framework.messenger.transports.*.retry_strategy`. Not
     * `MultiplierRetryStrategy`'s own constructor defaults: its multiplier is 1.
     */
    public const array RETRY_DEFAULTS = [
        'max_retries' => 3,
        'delay' => 1000,
        'multiplier' => 2,
        'max_delay' => 0,
        'jitter' => 0.1,
    ];

    /**
     * @param array<string, mixed>                                                                                       $options       transport options handed to the transport factory
     * @param null|array{max_retries?: int, delay?: int, multiplier?: float|int, max_delay?: int, jitter?: float}|string $retryStrategy a service id, or the options of the strategy
     */
    public function __construct(
        public string $dsn,
        public array $options = [],
        public string $serializer = self::DEFAULT_SERIALIZER,
        public array|string|null $retryStrategy = null,
        public ?string $failureTransport = null,
    ) {}

    /**
     * The strategy a transport without a configured one gets, equal to what the
     * configurator registers for `retryStrategy: null`.
     */
    public static function defaultRetryStrategy(): RetryStrategyInterface
    {
        return new ListedWaitsRetryStrategy();
    }
}
