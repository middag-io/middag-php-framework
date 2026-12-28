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
use Middag\Framework\Http\Client\DestinationGuardInterface;
use Middag\Framework\Http\Client\FinalRefusalRetryStrategy;
use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\Framework\Http\Client\LimitedRetryHttpClient;
use Middag\Framework\Http\Client\ProxyResolvingDestinationGuardInterface;
use Middag\Framework\Http\Client\SingleDeliveryHttpClient;
use Symfony\Component\HttpClient\Exception\TransportException;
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
     * {@see DefaultDestinationGuard} over `HttpClient::create()`. The guard sits inside the retry
     * decorator, so every retry attempt passes it again.
     *
     * `$allowPrivateNetwork` lets the client reach a private address and exists
     * on this call only: no option array and no environment variable does it.
     *
     * Only an `https://` destination is accepted, on the first request and on
     * every redirect, whatever the other arguments. An internal service or a
     * local server with a certificate of its own is reached with the `cafile`
     * option.
     *
     * With the guard on, the `base_uri` and `max_redirects` options (and the
     * `$baseUri` argument) apply at the guard level too: a relative URL is
     * resolved against the base URI before the destination check, and the
     * guard's own redirect loop honours `max_redirects` (0 returns the 3xx). It
     * gets the default `headers` too, to keep them from another origin, and the
     * limits of time and size. Every other option goes to the transport only.
     *
     * Every call has a limit of time and of size: 30 seconds in total, with
     * redirects, retries and waits, and 10 MB. A call, or a client in `$options`,
     * says its own: `max_duration` for the total, `timeout` for the silence it
     * accepts (and then no total cuts it), and `extra.max_bytes` for the size.
     *
     * Nothing is repeated unless a `$retry` strategy is given. With one, retry is
     * Symfony's `RetryableHttpClient`, with three limits. A request is sent at
     * most 3 times. A write (any method but GET, HEAD, OPTIONS and TRACE) is
     * repeated only when the request carries the header `Idempotency-Key`, and
     * then when the strategy says so: `GenericRetryStrategy` does not repeat a
     * POST after a 500 or a lost answer unless its codes say it, as in
     * `new GenericRetryStrategy([0, 423, 425, 429, 500, 502, 503, 504])`. And a
     * wait that does not fit in what is left of `max_duration`, or longer than
     * 30 seconds without it, is not made: the caller gets the answer that
     * arrived, with its `Retry-After`.
     *
     * With the native transport behind a proxy `primary_ip` is empty, so
     * `assertConnected()` does not run there.
     *
     * A destination the guard refuses is never asked again, whatever the
     * strategy says: on a redirect too, where the first server would get the
     * request once per attempt.
     *
     * A request whose method must not be repeated, such as a POST or a PATCH,
     * goes on a new connection: curl sends a request again by itself when a
     * connection it kept open closes with no answer.
     *
     * The stack ignores the proxy variables of the environment (`HTTP_PROXY`,
     * `HTTPS_PROXY`, `ALL_PROXY`). A component that needs a proxy passes the
     * `proxy` option in `$options`: a proxy given only per request is ignored by
     * this stack (it sets `no_proxy` to `*` when `$options` has no proxy). With a
     * proxy active the guard still checks the destination URL host on every hop, so a private destination is
     * refused whatever the proxy is; the `resolve` pin does not apply (the proxy
     * resolves the destination) and the connection to the proxy's own address,
     * even a private or loopback one, is accepted. The proxy still needs to block
     * private destinations by itself for what the URL check cannot see (a public
     * name the proxy resolves differently).
     *
     * @param array<string, mixed> $options    Symfony HttpClient default options
     * @param int                  $maxRetries at most 2, which is 3 attempts in total: a larger number counts as 2
     */
    public static function create(
        array $options = [],
        ?string $baseUri = null,
        ?RetryStrategyInterface $retry = null,
        int $maxRetries = LimitedRetryHttpClient::MAX_ATTEMPTS - 1,
        bool $allowPrivateNetwork = false,
    ): HttpClientInterface {
        return self::assemble($options, $baseUri, $retry, $maxRetries, $allowPrivateNetwork ? self::anyDestination() : new DefaultDestinationGuard());
    }

    /**
     * The PSR-18 view of a client built by {@see self::create()} or by a host.
     */
    public static function createPsr18(HttpClientInterface $client): Psr18Client
    {
        return new Psr18Client($client);
    }

    /**
     * A guard that accepts every address, a private one too.
     */
    private static function anyDestination(): ProxyResolvingDestinationGuardInterface
    {
        return new class implements ProxyResolvingDestinationGuardInterface {
            public function pin(string $host, string $url): string
            {
                return $this->resolveProxy($host)[0];
            }

            public function resolveProxy(string $host): array
            {
                $addresses = false !== filter_var($host, \FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);

                if ([] === $addresses) {
                    throw new TransportException(\sprintf('Could not resolve host "%s".', $host));
                }

                return $addresses;
            }

            public function assertConnected(string $ip, string $url): void {}
        };
    }

    /**
     * The stack of {@see self::create()} with the guard given (null leaves it out).
     * Private: tests reach it by reflection to script the guard's DNS.
     *
     * @param array<string, mixed> $options
     */
    private static function assemble(array $options, ?string $baseUri, ?RetryStrategyInterface $retry, int $maxRetries, ?DestinationGuardInterface $guard): HttpClientInterface
    {
        if (null !== $baseUri && '' !== $baseUri) {
            $options['base_uri'] = $baseUri;
        }

        if (!isset($options['proxy'])) {
            // `*` disables the proxy variables of the environment; an explicit proxy stays the caller's decision.
            $options['no_proxy'] = '*';
        }

        $client = new SingleDeliveryHttpClient(HttpClient::create($options), $options);

        if ($guard instanceof DestinationGuardInterface) {
            $client = self::guard($client, $guard, $options);
        }

        if ($retry instanceof RetryStrategyInterface) {
            $client = self::retrying($client, $retry, $maxRetries);
        }

        return $client;
    }

    /**
     * Private: tests reach it by reflection to give the transport.
     */
    private static function retrying(HttpClientInterface $client, RetryStrategyInterface $strategy, int $maxRetries): HttpClientInterface
    {
        return new LimitedRetryHttpClient(new RetryableHttpClient($client, new FinalRefusalRetryStrategy($strategy)), $maxRetries);
    }

    /**
     * Wraps the transport in the guard and gives the guard the options it needs
     * itself: the proxy (or that there is none) to tell the proxy's address from
     * a destination's, and `base_uri`, `max_redirects`, `headers` and the limits
     * of time and size, which the guard's request and redirect loop apply (the
     * transport gets `max_redirects` 0).
     *
     * @param array<string, mixed> $options
     */
    private static function guard(HttpClientInterface $client, DestinationGuardInterface $guard, array $options): HttpClientInterface
    {
        $proxy = $options['proxy'] ?? null;
        $guardOptions = null === $proxy
            ? ['no_proxy' => '*']
            : ['proxy' => $proxy] + (isset($options['no_proxy']) ? ['no_proxy' => $options['no_proxy']] : []);

        foreach (['base_uri', 'max_redirects', 'headers', 'timeout', 'max_duration'] as $key) {
            if (isset($options[$key])) {
                $guardOptions[$key] = $options[$key];
            }
        }

        if (isset($options['extra']['max_bytes'])) {
            $guardOptions['extra']['max_bytes'] = $options['extra']['max_bytes'];
        }

        return (new GuardedHttpClient($client, $guard))->withOptions($guardOptions);
    }
}
