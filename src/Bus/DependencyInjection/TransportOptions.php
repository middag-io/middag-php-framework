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

use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;

/**
 * One transport of {@see MessengerOptions}.
 *
 * `$retryStrategy` is the id of a service that implements
 * `RetryStrategyInterface`, or an array that fills a
 * `MultiplierRetryStrategy` with Symfony's defaults for the missing keys:
 * `max_retries` (3), `delay` (1000 ms), `multiplier` (2), `max_delay` (0, no
 * maximum) and `jitter` (0.1).
 *
 * @api
 */
final readonly class TransportOptions
{
    public const string DEFAULT_SERIALIZER = 'messenger.default_serializer';

    /**
     * FrameworkBundle's default of `framework.messenger.transports.*.retry_strategy`.
     * Not `MultiplierRetryStrategy`'s own constructor defaults: its multiplier is 1.
     * The configurator and the standalone runtime both read this one table.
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
     * @param null|array{max_retries?: int, delay?: int, multiplier?: float|int, max_delay?: int, jitter?: float}|string $retryStrategy a service id, or the options of the multiplier strategy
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
    public static function defaultRetryStrategy(): MultiplierRetryStrategy
    {
        return new MultiplierRetryStrategy(
            self::RETRY_DEFAULTS['max_retries'],
            self::RETRY_DEFAULTS['delay'],
            self::RETRY_DEFAULTS['multiplier'],
            self::RETRY_DEFAULTS['max_delay'],
            self::RETRY_DEFAULTS['jitter'],
        );
    }
}
