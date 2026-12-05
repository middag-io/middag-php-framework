<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Client;

use Generator;
use InvalidArgumentException;
use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\HttpClientTrait;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Guards the destination of every request and of every redirect hop (FW-023).
 *
 * For each hop it asks the {@see DestinationGuardInterface} for the address to
 * connect to and pins it through the `resolve` option, so DNS is not resolved a
 * second time between the check and the connection (DNS rebinding). It also
 * passes the address the transport reports (`primary_ip`) back to the guard.
 *
 * The decorator owns the redirect loop: the inner client is called with
 * `max_redirects` 0 and the redirects are followed here, through
 * {@see AsyncContext::replaceRequest()}, so every hop passes the guard. The rules
 * are Symfony's: 303 turns any method into GET (HEAD stays HEAD), 301 and 302
 * turn POST into GET, the body and its headers go with the method, and
 * `Authorization` and `Cookie` do not leave the original scheme, host and port.
 *
 * Symfony's own redirect loop is not an extension point (`@internal` trait on
 * 8.x, inline in `NoPrivateNetworkHttpClient` on 7.x), so this is a copy of the
 * behaviour on the public pieces. {@see self::REVIEWED_MAJORS} lists the
 * `symfony/http-client` majors whose loop was compared with this one.
 *
 * A caller's `resolve` option never reaches the transport: the guard decides
 * where the connection goes.
 *
 * With a proxy active (the `proxy` option: factory default, `withOptions()` or
 * per request) the destination URL host is still checked by the guard on every
 * hop, so a private destination is refused whatever the proxy is. The `resolve`
 * pin does not apply, because the proxy resolves the destination, and the
 * connected address equal to the proxy's own is accepted; any other connected
 * address still goes through {@see DestinationGuardInterface::assertConnected()}.
 * The proxy's addresses come from the guard's own DNS seam
 * ({@see ProxyResolvingDestinationGuardInterface}) or from an IP literal.
 *
 * @api
 */
final class GuardedHttpClient implements HttpClientInterface, ResetInterface
{
    use AsyncDecoratorTrait;

    use HttpClientTrait;

    /**
     * The majors of `symfony/http-client` whose redirect loop was reviewed
     * against this class. Raising the list is a code review of the loop.
     *
     * @internal
     */
    public const array REVIEWED_MAJORS = [7, 8];

    /** @var array<string, mixed> */
    private array $defaultOptions = self::OPTIONS_DEFAULTS;

    /** @var array<string, mixed> */
    private array $configuredOptions = [];

    /** @var array<string, null> */
    private array $noAuthOptions = ['auth_basic' => null, 'auth_bearer' => null];

    public function __construct(
        private HttpClientInterface $client,
        private readonly DestinationGuardInterface $guard,
    ) {
        try {
            $client->withOptions(['auth_ntlm' => null]);
            $this->noAuthOptions['auth_ntlm'] = null;
        } catch (InvalidArgumentException) {
            // The decorated client does not support NTLM.
        }
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $givenOptions = $options;
        [$url, $options] = self::prepareRequest($method, $url, $options, $this->defaultOptions, true);

        // Pass only what the caller gave and what this decorator needs, so the inner client applies its own defaults to the rest.
        $options = array_intersect_key($options, $givenOptions + $this->configuredOptions + ['headers' => true, 'normalized_headers' => true, 'body' => true, 'resolve' => true, 'max_redirects' => true]);

        if (!isset(self::normalizeHeaders($givenOptions['headers'] ?? [])['accept'])) {
            unset($options['normalized_headers']['accept']);
            $options['headers'] = array_merge([], ...array_values($options['normalized_headers']));
        }

        $redirectHeaders = parse_url($url['authority']);
        $redirectHeaders['scheme'] = $url['scheme'];
        $host = $redirectHeaders['host'];
        $url = implode('', $url);
        $guard = $this->guard;

        $this->pinDestination($host, $url, $options);

        // With a proxy the transport reports the proxy's address as the connected one; the
        // proxy's addresses are resolved again whenever the connected address changes, not once per request.
        $proxyOptions = array_intersect_key($options, ['proxy' => true, 'no_proxy' => true]);
        $self = $this;
        $onProgress = $options['on_progress'] ?? null;

        // The last connected address of this request, kept by reference in
        // the callback rather than as a function-static variable.
        $lastPrimaryIp = '';

        $options['on_progress'] = static function (int $dlNow, int $dlSize, array $info) use ($onProgress, $guard, $self, $proxyOptions, &$lastPrimaryIp): void {
            if (!\in_array($info['primary_ip'] ?? '', ['', $lastPrimaryIp], true)) {
                if (!self::isProxyAddress($info['primary_ip'], $self->proxyAddresses($proxyOptions, (string) parse_url($info['url'] ?? '', \PHP_URL_HOST)))) {
                    $guard->assertConnected($info['primary_ip'], $info['url']);
                }

                $lastPrimaryIp = $info['primary_ip'];
            }

            if (null !== $onProgress) {
                $onProgress($dlNow, $dlSize, $info);
            }
        };

        if (0 >= $maxRedirects = $options['max_redirects']) {
            return new AsyncResponse($this->client, $method, $url, $options);
        }

        // $url already contains the query: it must not be added again to redirect targets.
        unset($options['query']);
        $options['max_redirects'] = 0;
        $redirectHeaders['with_auth'] = $redirectHeaders['no_auth'] = $options['headers'];
        $bodyOffset = \is_resource($options['body']) && stream_get_meta_data($options['body'])['seekable'] ? ftell($options['body']) : false;

        if (isset($options['normalized_headers']['host']) || isset($options['normalized_headers']['authorization']) || isset($options['normalized_headers']['cookie'])) {
            $redirectHeaders['no_auth'] = array_filter($redirectHeaders['no_auth'], static fn ($h): bool => 0 !== stripos($h, 'Host:') && 0 !== stripos($h, 'Authorization:') && 0 !== stripos($h, 'Cookie:'));
        }

        $noAuthOptions = $this->noAuthOptions;
        $redirectCount = 0;

        return new AsyncResponse($this->client, $method, $url, $options, static function (ChunkInterface $chunk, AsyncContext $context) use (&$method, &$options, $maxRedirects, &$redirectHeaders, $noAuthOptions, $self, $bodyOffset, &$redirectCount): Generator {
            if (null !== $chunk->getError() || $chunk->isTimeout() || !$chunk->isFirst()) {
                yield $chunk;

                return;
            }

            $statusCode = $context->getStatusCode();

            if ($statusCode < 300 || 400 <= $statusCode || null === $url = $context->getInfo('redirect_url')) {
                $context->passthru();

                yield $chunk;

                return;
            }

            // Every hop passes the guard and pins the address it checked.
            $self->pinDestination((string) parse_url($url, \PHP_URL_HOST), $url, $options);

            // Do like curl and browsers: turn POST to GET on 301, 302 and 303.
            if (303 === $statusCode || 'POST' === $method && \in_array($statusCode, [301, 302], true)) {
                $method = 'HEAD' === $method ? 'HEAD' : 'GET';
                unset($options['body'], $options['json']);

                if (isset($options['normalized_headers']['content-length']) || isset($options['normalized_headers']['content-type']) || isset($options['normalized_headers']['transfer-encoding'])) {
                    $filterContentHeaders = static fn ($h): bool => 0 !== stripos($h, 'Content-Length:') && 0 !== stripos($h, 'Content-Type:') && 0 !== stripos($h, 'Transfer-Encoding:');
                    $options['headers'] = array_filter($options['headers'], $filterContentHeaders);
                    $redirectHeaders['no_auth'] = array_filter($redirectHeaders['no_auth'], $filterContentHeaders);
                    $redirectHeaders['with_auth'] = array_filter($redirectHeaders['with_auth'], $filterContentHeaders);
                }
            } elseif (false !== $bodyOffset && isset($options['body'])) {
                fseek($options['body'], $bodyOffset);
            }

            // Authorization and Cookie MUST NOT follow, except within the initial scheme, host and port.
            $hopHost = parse_url($url, \PHP_URL_HOST);
            $port = parse_url($url, \PHP_URL_PORT);
            $sameOrigin = parse_url($url, \PHP_URL_SCHEME) . ':' === $redirectHeaders['scheme'] && $redirectHeaders['host'] === $hopHost && ($redirectHeaders['port'] ?? null) === $port;
            $options['headers'] = $sameOrigin ? $redirectHeaders['with_auth'] : $redirectHeaders['no_auth'];

            $context->setInfo('redirect_count', ++$redirectCount);

            // The decorated client must not add its default credentials either.
            $context->replaceRequest($method, $url, $sameOrigin ? $options : [
                'headers' => $options['headers'] + ['Authorization' => [], 'Cookie' => []],
                'extra' => ['skip_default_credentials' => true] + ($options['extra'] ?? []),
            ] + $noAuthOptions + $options);

            if ($redirectCount >= $maxRedirects) {
                $context->passthru();
            }
        });
    }

    public function withOptions(array $options): static
    {
        $clone = clone $this;
        $clone->client = $this->client->withOptions($options);
        $clone->defaultOptions = self::mergeDefaultOptions($options, $this->defaultOptions);
        $clone->configuredOptions = $options + $this->configuredOptions;

        return $clone;
    }

    public function reset(): void
    {
        if ($this->client instanceof ResetInterface) {
            $this->client->reset();
        }
    }

    /**
     * Asks the guard for the address of this hop and pins it. Only the checked
     * address is ever passed on: a `resolve` entry of the caller is replaced.
     *
     * @param array<string, mixed> $options
     *
     * @internal called from the redirect loop
     */
    public function pinDestination(string $host, string $url, array &$options): void
    {
        $bare = trim($host, '[]');
        $ip = $this->guard->pin($bare, $url);

        if (null !== $this->proxyHost($options, $bare)) {
            // The proxy resolves the destination: the URL host was checked above, but there is nothing to pin.
            $options['resolve'] = [];

            return;
        }
        $packed = false === filter_var($ip, \FILTER_VALIDATE_IP) ? false : inet_pton($ip);

        if (false === $packed) {
            throw new TransportException(\sprintf('The destination guard returned "%s", which is not an IP address, for "%s".', $ip, $url));
        }

        $literal = false !== filter_var($bare, \FILTER_VALIDATE_IP);

        if ($literal) {
            // An IP literal is not resolved: the guard must have checked that very address.
            if (inet_pton($bare) !== $packed) {
                throw new TransportException(\sprintf('The destination guard returned "%s" for the literal address "%s" of "%s".', $ip, $bare, $url));
            }

            $options['resolve'] = [];

            return;
        }

        $options['resolve'] = [strtolower($bare) => $ip];
    }

    /**
     * The host of the proxy in effect for this request (the factory default, a
     * `withOptions()` call or the request's own option), or null without one.
     *
     * The `no_proxy` option is honoured the way the transport does: a destination
     * it names (`*`, a host, or a domain suffix) is connected to directly, so it is
     * pinned like any other.
     *
     * @param array<string, mixed> $options
     */
    private function proxyHost(array $options, string $destinationHost): ?string
    {
        $proxy = $options['proxy'] ?? null;

        if (!\is_string($proxy) || '' === $proxy || $this->bypassesProxy($options['no_proxy'] ?? null, $destinationHost)) {
            return null;
        }

        $host = parse_url(str_contains($proxy, '://') ? $proxy : 'http://' . $proxy, \PHP_URL_HOST);

        return \is_string($host) && '' !== $host ? trim($host, '[]') : null;
    }

    /**
     * The binary addresses the connection to the proxy may report, resolved
     * through the guard's seam.
     *
     * @param array<string, mixed> $options
     *
     * @return list<string>
     */
    private function proxyAddresses(array $options, string $destinationHost): array
    {
        $host = $this->proxyHost($options, $destinationHost);

        if (null === $host) {
            return [];
        }

        if (false !== filter_var($host, \FILTER_VALIDATE_IP)) {
            $addresses = [$host];
        } elseif ($this->guard instanceof ProxyResolvingDestinationGuardInterface) {
            $addresses = $this->guard->resolveProxy($host);
        } else {
            return [];
        }

        $packed = [];

        foreach ($addresses as $address) {
            $binary = @inet_pton($address);

            if (false !== $binary) {
                $packed[] = $binary;
            }
        }

        return $packed;
    }

    /**
     * @param list<string> $proxyAddresses binary addresses from {@see self::proxyAddresses()}
     */
    private static function isProxyAddress(string $ip, array $proxyAddresses): bool
    {
        $binary = @inet_pton(trim($ip, '[]'));

        return false !== $binary && \in_array($binary, $proxyAddresses, true);
    }

    private function bypassesProxy(mixed $noProxy, string $destinationHost): bool
    {
        if (!\is_string($noProxy) || '' === trim($noProxy)) {
            return false;
        }

        $destination = strtolower(trim($destinationHost, '[].'));

        foreach (explode(',', $noProxy) as $entry) {
            $entry = strtolower(trim($entry));

            if ('*' === $entry) {
                return true;
            }

            $entry = ltrim($entry, '.');

            if ('' !== $entry && ($destination === $entry || str_ends_with($destination, '.' . $entry))) {
                return true;
            }
        }

        return false;
    }
}
