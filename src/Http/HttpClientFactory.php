<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http;

use Middag\Framework\Http\Client\DefaultDestinationGuard;
use Middag\Framework\Http\Client\GuardedHttpClient;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Retry\RetryStrategyInterface;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds the standalone HTTP client over Symfony's (FW-023).
 *
 * The contract is {@see HttpClientInterface}; domain code type-hints it (or the
 * PSR-18 `ClientInterface`) and never this class. Failure rules are Symfony's:
 * a refused destination or a transport failure throws a
 * `TransportExceptionInterface`, and a 4xx or 5xx status throws when the
 * content or status is read.
 *
 * @api
 */
final class HttpClientFactory
{
    /**
     * Builds the standalone stack, outermost first: `RetryableHttpClient` (only
     * with a `$retry` strategy) over {@see GuardedHttpClient} with the
     * {@see DefaultDestinationGuard} (left out only when `$allowPrivateNetwork`
     * is true) over `HttpClient::create()`. The guard sits inside the retry
     * decorator, so every retry attempt passes it again.
     *
     * `$allowPrivateNetwork` is the one opt-out of the guard and exists on this
     * call only: no option array and no environment variable turns it off.
     *
     * The stack ignores the proxy variables of the environment (`HTTP_PROXY`,
     * `http_proxy`, `ALL_PROXY`): a proxy resolves the host itself and would
     * bypass the destination check. A product that needs a proxy passes the
     * `proxy` option and the proxy must then block private destinations on its
     * own.
     *
     * @param array<string, mixed> $options Symfony HttpClient default options
     */
    public static function create(
        array $options = [],
        ?string $baseUri = null,
        ?RetryStrategyInterface $retry = null,
        int $maxRetries = 3,
        bool $allowPrivateNetwork = false,
    ): HttpClientInterface {
        if (null !== $baseUri && '' !== $baseUri) {
            $options['base_uri'] = $baseUri;
        }

        if (!isset($options['proxy'])) {
            // `*` disables the proxy variables of the environment; an explicit proxy stays the caller's decision.
            $options['no_proxy'] = '*';
        }

        $client = HttpClient::create($options);

        if (!$allowPrivateNetwork) {
            $client = new GuardedHttpClient($client, new DefaultDestinationGuard());
        }

        if ($retry instanceof RetryStrategyInterface) {
            $client = new RetryableHttpClient($client, $retry, $maxRetries);
        }

        return $client;
    }

    /**
     * The PSR-18 view of a client built by {@see self::create()} or by a host.
     */
    public static function createPsr18(HttpClientInterface $client): Psr18Client
    {
        return new Psr18Client($client);
    }
}
