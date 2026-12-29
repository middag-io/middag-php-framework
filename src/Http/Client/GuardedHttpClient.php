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

use Closure;
use Generator;
use InvalidArgumentException;
use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\HttpClientTrait;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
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
 * turn POST into GET, the body and its headers go with the method. Three rules
 * are not Symfony's.
 *
 * A write does not go to another scheme, host or port because an answer said so:
 * a redirect that keeps the method and the body, as 307 and 308 do, is followed
 * only within the origin of the request, or to one that the call names in the
 * option `extra.redirect_origins`. To any other the call ends, the message says
 * which origin it was, and the failure has an {@see UnknownOutcomeException}
 * among the previous ones, because the first server had the request. A POST that
 * a 301, a 302 or a 303 turns into GET changes nothing at the new address: a
 * write that has to reach it is configured with the final address.
 *
 * A credential does not leave the original scheme, host and port. A key or a
 * signature travels in a header of any name, so only the headers that describe
 * the content, and the key against repetition ({@see self::FOLLOWING_HEADERS}) go to another origin, and the
 * client certificate stays behind too. Give default headers with
 * {@see self::withOptions()}, and not to the decorated client: this decorator
 * cannot hold back the ones that it does not know.
 *
 * Every call has a limit of time and of size. One that says neither `timeout`
 * nor `max_duration` has {@see self::DEFAULT_MAX_DURATION} seconds in total, with
 * its redirects. One that says its `timeout`, which is of silence, keeps it, and
 * no total cuts it. An answer larger than {@see self::DEFAULT_MAX_BYTES} is
 * refused while it is read, and a call that expects more says it in the option
 * `extra.max_bytes`. This decorator does not see the defaults of the decorated
 * client: give both with {@see self::withOptions()}.
 *
 * No answer to a write is not a failure: when the request may have arrived, the
 * exception has an {@see UnknownOutcomeException} among the previous ones.
 *
 * Only HTTPS leaves. An `http://` destination is refused with a
 * `TransportException`, on the first request and on a redirect, even to the
 * same host. The rule is of the destination: a proxy may speak plain HTTP.
 *
 * A host written with percent-encoding is decoded before the guard sees it,
 * and the transport gets the decoded host, so the guard, the pin and the
 * connection agree on one name; a host that is not a valid name once decoded
 * is refused.
 *
 * Symfony's own redirect loop is not an extension point (`@internal` trait on
 * 8.x, inline in `NoPrivateNetworkHttpClient` on 7.x), so this is a copy of the
 * behaviour on the public pieces. {@see self::REVIEWED_MAJORS} lists the
 * `symfony/http-client` majors whose loop was compared with this one.
 *
 * A request whose method must not be repeated, such as a POST or a PATCH, goes
 * on a new connection, because curl sends a request again by itself when a
 * connection it kept open closes with no answer. For that this decorator sets
 * `extra.curl` on the request, and Symfony takes the `extra.curl` of a request
 * in place of the default one: give default curl options with
 * {@see self::withOptions()}, and not to the decorated client.
 *
 * A caller's `resolve` option never reaches the transport: the guard decides
 * where the connection goes.
 *
 * With a proxy active (the `proxy` option: factory default, `withOptions()` or
 * per request) the destination URL host is still checked by the guard on every
 * hop, so a private destination is refused whatever the proxy is. The address
 * the guard returns is still pinned: the pin is unused when the proxy resolves
 * the destination, and it holds when the transport connects directly (a
 * `no_proxy` entry the transport reads differently) or resolves for a
 * `socks4://` or `socks5://` proxy. A guard that returns no address for a
 * proxied host is accepted only with a proxy that resolves the destination
 * itself (HTTP, `socks4a://`, `socks5h://`). A numeric proxy host that is not
 * a canonical IP literal (decimal, octal, hex, short forms) is refused. The connected address equal to the proxy's own is
 * accepted; any other connected address still goes through
 * {@see DestinationGuardInterface::assertConnected()}. The proxy's addresses
 * come from {@see ProxyResolvingDestinationGuardInterface::resolveProxy()},
 * called once per request, on the first hop that uses the proxy and before
 * the request is handed to the transport, for an IP literal and for a name;
 * later hops reuse the pinned proxy. A proxy given by name reaches the transport as
 * the first address the guard accepted for it (scheme, credentials and port
 * kept), so the transport never resolves the name itself and a name rebound
 * after the check cannot carry the request, nor its `Proxy-Authorization`, to
 * a refused address; a name the guard gives no address for is refused before
 * any request. An `https://` proxy keeps its name, because its certificate is
 * verified against it. With a guard that does not implement the interface,
 * only an IP literal is accepted: a proxy given by name is refused before any
 * request.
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

    /** The whole time of a call that says no time of its own, in seconds. */
    public const float DEFAULT_MAX_DURATION = 30.0;

    /** The largest answer of a call that says no `extra.max_bytes`: 10 MB. */
    public const int DEFAULT_MAX_BYTES = 10 * 1024 * 1024;

    /** The headers that follow a redirect to another origin: none of them says who calls. */
    private const array FOLLOWING_HEADERS = [
        'accept', 'accept-encoding', 'accept-language', 'cache-control',
        'content-encoding', 'content-language', 'content-length', 'content-type',
        'idempotency-key', 'range', 'transfer-encoding', 'user-agent',
    ];

    /** @var array<string, mixed> */
    private array $defaultOptions = self::OPTIONS_DEFAULTS;

    /** @var array<string, mixed> */
    private array $configuredOptions = [];

    /** @var array<string, null> */
    private array $noAuthOptions = ['auth_basic' => null, 'auth_bearer' => null, 'local_cert' => null, 'local_pk' => null, 'passphrase' => null];

    private HttpClientInterface $client;

    public function __construct(
        HttpClientInterface $client,
        private readonly DestinationGuardInterface $guard,
    ) {
        $this->client = $client instanceof SingleDeliveryHttpClient ? $client : new SingleDeliveryHttpClient($client);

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

        // Before Symfony parses it: since symfony/http-client 7.4.27 and
        // 8.1.x, prepareRequest() refuses a percent-encoded host outright,
        // so the decoding this decorator promises has to happen first. A
        // host that is not a valid name once decoded is refused here, with
        // this decorator's own message, instead of Symfony's. A relative URL
        // carries no host and passes through untouched; the authority merged
        // from a base_uri is normalized again below.
        [$url] = self::normalizeUrlHost($url);

        // Read before Symfony too, which turns a user and a password into the header `Authorization`.
        $addresses = array_map(static fn (mixed $address): string => \is_array($address) ? implode('', $address) : (string) $address, [$url, $options['base_uri'] ?? null, $this->defaultOptions['base_uri'] ?? null]);
        $withCredential = array_filter($addresses, static fn (string $address): bool => null !== parse_url($address, \PHP_URL_USER));

        [$url, $options] = self::prepareRequest($method, $url, $options, $this->defaultOptions, true);

        $maxBytes = $options['extra']['max_bytes'] ?? self::DEFAULT_MAX_BYTES;

        if (!\is_int($maxBytes) || $maxBytes < 1) {
            throw new InvalidArgumentException('The option "extra.max_bytes" must be a number of bytes above 0.');
        }

        $acceptedOrigins = self::acceptedOrigins($options['extra']['redirect_origins'] ?? []);

        unset($options['extra']['max_bytes'], $options['extra']['redirect_origins']);

        if (!isset($givenOptions['timeout']) && !isset($givenOptions['max_duration']) && !isset($this->configuredOptions['timeout']) && !isset($this->configuredOptions['max_duration'])) {
            $givenOptions['max_duration'] = $options['max_duration'] = self::DEFAULT_MAX_DURATION;
        }

        // Pass only what the caller gave and what this decorator needs, so the inner client applies its own defaults to the rest.
        $options = array_intersect_key($options, $givenOptions + $this->configuredOptions + ['headers' => true, 'normalized_headers' => true, 'body' => true, 'resolve' => true, 'max_redirects' => true]);

        if (!isset(self::normalizeHeaders($givenOptions['headers'] ?? [])['accept'])) {
            unset($options['normalized_headers']['accept']);
            $options['headers'] = array_merge([], ...array_values($options['normalized_headers']));
        }

        // prepareRequest() has already resolved the authority, so it carries a
        // host; the defaults only state that to the analyser.
        $redirectHeaders = parse_url($url['authority']) ?: [];
        $parsedHost = $redirectHeaders['host'] ?? '';
        $redirectHeaders['scheme'] = $url['scheme'];
        $host = self::normalizeHost($parsedHost, implode('', $url));
        $redirectHeaders['host'] = $host;

        if ($host !== $parsedHost) {
            // The transport gets the host the guard checked, not its percent-encoded form.
            $url['authority'] = '//' . $host . substr($url['authority'], 2 + \strlen($parsedHost));
        }

        $url = implode('', $url);

        if (!self::isHttps($url)) {
            throw new TransportException(\sprintf('The address "%s" is not HTTPS, and only HTTPS is allowed. Change it to "https://" where it is configured.', self::origin($url)));
        }

        if ([] !== $withCredential) {
            throw self::credentialInAddress(reset($withCredential));
        }

        $guard = $this->guard;

        // The proxy this request connects through, pinned on the first hop
        // that uses it: its URL as handed to the transport and the binary
        // addresses the connection to it may report.
        $pinnedProxy = null;

        $this->pinDestination($host, $url, $options, $pinnedProxy);

        // With a proxy the transport reports the proxy's address as the connected one:
        // the address pinned for the proxy is accepted for it, anything else is checked.
        $proxyOptions = array_intersect_key($options, ['proxy' => true, 'no_proxy' => true]);
        $self = $this;
        $onProgress = $options['on_progress'] ?? null;

        // The last connected address of this request, kept by reference in
        // the callback rather than as a function-static variable.
        $lastPrimaryIp = '';

        $options['on_progress'] = static function (int $dlNow, int $dlSize, array $info) use ($onProgress, $guard, $self, $proxyOptions, &$lastPrimaryIp, &$pinnedProxy): void {
            if (!\in_array($info['primary_ip'] ?? '', ['', $lastPrimaryIp], true)) {
                if (!self::isProxyAddress($info['primary_ip'], $self->connectedProxyAddresses(null === $pinnedProxy ? $proxyOptions : ['proxy' => $pinnedProxy['proxy']] + $proxyOptions, (string) parse_url($info['url'] ?? '', \PHP_URL_HOST), $pinnedProxy))) {
                    try {
                        $guard->assertConnected($info['primary_ip'], $info['url']);
                    } catch (TransportExceptionInterface $refusal) {
                        throw new RefusedDestinationException($refusal);
                    }
                }

                $lastPrimaryIp = $info['primary_ip'];
            }

            if (null !== $onProgress) {
                $onProgress($dlNow, $dlSize, $info);
            }
        };

        if (0 >= $maxRedirects = $options['max_redirects']) {
            return new AsyncResponse($this->client, $method, $url, $options, self::lastHop($method, self::limitedTo($maxBytes)));
        }

        $limited = self::limitedTo($maxBytes);

        // $url already contains the query: it must not be added again to redirect targets.
        unset($options['query']);
        $options['max_redirects'] = 0;
        $redirectHeaders['with_auth'] = $options['headers'];
        $redirectHeaders['no_auth'] = array_filter($options['headers'], static fn (string $line): bool => \in_array(strtolower((string) strstr($line, ':', true)), self::FOLLOWING_HEADERS, true));

        // An empty value keeps the decorated client from adding its default for the name. `Host` is the transport's own to set.
        $withheld = array_fill_keys(array_diff(array_keys($options['normalized_headers']), self::FOLLOWING_HEADERS, ['host']), []) + ['authorization' => [], 'cookie' => []];
        $bodyOffset = \is_resource($options['body']) && stream_get_meta_data($options['body'])['seekable'] ? ftell($options['body']) : false;

        $noAuthOptions = $this->noAuthOptions;
        $initialOrigin = self::comparableOrigin($url);
        $redirectCount = 0;

        return new AsyncResponse($this->client, $method, $url, $options, static function (ChunkInterface $chunk, AsyncContext $context) use (&$method, &$options, $maxRedirects, &$redirectHeaders, $withheld, $noAuthOptions, $self, $bodyOffset, $limited, $acceptedOrigins, $initialOrigin, &$redirectCount, &$lastPrimaryIp, &$pinnedProxy): Generator {
            if (null !== $chunk->getError()) {
                yield from self::unanswered($method, $chunk, $context);

                return;
            }

            if (!$chunk->isFirst()) {
                yield from $limited($chunk, $context);

                return;
            }

            $statusCode = $context->getStatusCode();

            if ($statusCode < 300 || 400 <= $statusCode || null === $url = $context->getInfo('redirect_url')) {
                $context->passthru($limited);

                yield $chunk;

                return;
            }

            // Do like curl and browsers: turn POST to GET on 301, 302 and 303.
            $turnsIntoGet = 303 === $statusCode || 'POST' === $method && \in_array($statusCode, [301, 302], true);

            try {
                [$url, $hopHost] = self::normalizeUrlHost($url);
                $sameOrigin = self::comparableOrigin($url) === $initialOrigin;
                // A reading that has a body carries data too.
                $isWrite = !\in_array($method, LimitedRetryHttpClient::READS, true) || !\in_array($options['body'] ?? '', ['', []], true);

                if (!$sameOrigin && !$turnsIntoGet && $isWrite && !\in_array(self::comparableOrigin($url), $acceptedOrigins, true)) {
                    throw new UnknownOutcomeException(new TransportException(\sprintf('The answer %d of "%s" sends the %s to "%s", and a write, or a call with a body, does not go to another address by itself. Ask the other system whether it did it, and configure the final address, or name the origin in the option "extra.redirect_origins".', $statusCode, self::origin((string) $context->getInfo('url')), $method, self::origin($url))));
                }

                if (null !== parse_url($url, \PHP_URL_USER)) {
                    throw self::credentialInAddress($url);
                }

                // A hop never leaves HTTPS for HTTP, not even on the same host (FW-023, Deliberate exceptions).
                if (!self::isHttps($url)) {
                    throw new TransportException(\sprintf('The redirect from "%s" to "%s" leaves HTTPS for HTTP and is refused.', self::origin((string) $context->getInfo('url')), self::origin($url)));
                }

                // Every hop passes the guard and pins the address it checked.
                $self->pinDestination($hopHost, $url, $options, $pinnedProxy);
            } catch (TransportExceptionInterface $refusal) {
                // Final, as a refusal of the first request is.
                throw new RefusedDestinationException($refusal);
            }

            if ($turnsIntoGet) {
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

            // A credential does not follow, except within the initial scheme, host and port.
            $options['headers'] = $sameOrigin ? $redirectHeaders['with_auth'] : $redirectHeaders['no_auth'];

            $context->setInfo('redirect_count', ++$redirectCount);

            // The next hop's connection is checked even when it reports the address of this one.
            $lastPrimaryIp = '';

            // The decorated client must not add its default credentials either.
            $hop = $context->replaceRequest($method, $url, $sameOrigin ? $options : [
                'headers' => $options['headers'] + $withheld,
                'extra' => ['skip_default_credentials' => true] + ($options['extra'] ?? []),
            ] + $noAuthOptions + $options);

            // The hop got what was left of the time limit. A decorator that
            // retries reads the limit together with the time of the last hop, so
            // the limit this response reports has to be the one of that hop.
            if (null !== $timeLeft = $hop->getInfo('max_duration')) {
                $context->setInfo('max_duration', $timeLeft);
            }

            if ($redirectCount >= $maxRedirects) {
                $context->passthru(self::lastHop($method, $limited));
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
     * A proxy passes the guard's proxy policy on the first hop that uses it,
     * before any connection, and is pinned: a proxy given by name is handed to
     * the transport as the address the guard accepted. Later hops through the
     * same proxy reuse that pin and do not ask the guard again, so the guard
     * only ever sees the proxy as it was configured.
     *
     * @param array<string, mixed>                               $options
     * @param null|array{proxy: string, addresses: list<string>} $pinnedProxy the proxy pinned by an earlier hop of this request, updated here
     *
     * @internal called from the redirect loop
     */
    public function pinDestination(string $host, string $url, array &$options, ?array &$pinnedProxy = null): void
    {
        $bare = trim($host, '[]');
        $ip = $this->guard->pin($bare, $url);
        $proxyHost = $this->proxyHost($options, $bare);

        if (null !== $proxyHost && 1 === preg_match('/^(?:0x[0-9a-f]*|\d+)(?:\.(?:0x[0-9a-f]*|\d+)){0,3}$/i', $proxyHost) && false === filter_var($proxyHost, \FILTER_VALIDATE_IP)) {
            // A decimal, octal, hex or short numeric proxy host is an address the guard would read as a name.
            throw new TransportException(\sprintf('The proxy host "%s" is an ambiguous numeric address and is refused.', $proxyHost));
        }

        if (null !== $proxyHost && !$this->guard instanceof ProxyResolvingDestinationGuardInterface && false === filter_var($proxyHost, \FILTER_VALIDATE_IP)) {
            throw new TransportException(\sprintf('The proxy host "%s" is a name, and the destination guard cannot resolve a proxy: give the proxy as an IP address or use a guard that implements %s.', $proxyHost, ProxyResolvingDestinationGuardInterface::class));
        }

        if (null !== $proxyHost && $this->guard instanceof ProxyResolvingDestinationGuardInterface && (null === $pinnedProxy || $pinnedProxy['proxy'] !== $options['proxy'])) {
            // The proxy passes the guard's proxy policy before any connection: an IP
            // literal as it is, a name by the addresses the guard resolves for it.
            [$options['proxy'], $connectable] = $this->pinProxy((string) $options['proxy'], $proxyHost, $this->guard->resolveProxy($proxyHost));
            $pinnedProxy = ['proxy' => $options['proxy'], 'addresses' => $this->packed($connectable)];
            $proxyHost = $this->proxyHost($options, $bare);
        }

        if (null !== $proxyHost && false === filter_var($ip, \FILTER_VALIDATE_IP)) {
            // The guard gave no address for a proxied destination: the proxy must resolve it.
            if ($this->resolvesLocally($options['proxy'])) {
                throw new TransportException(\sprintf('The destination guard returned "%s" for "%s", but the proxy leaves name resolution to the client, so the connection cannot be pinned.', $ip, $url));
            }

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
     * The binary addresses the connection to the proxy of this destination may
     * report: none when the destination bypasses the proxy, the pinned ones
     * when a hop pinned the proxy, otherwise those the guard resolves now.
     *
     * @param array<string, mixed>                               $options
     * @param null|array{proxy: string, addresses: list<string>} $pinnedProxy
     *
     * @return list<string>
     *
     * @internal called from the progress callback
     */
    public function connectedProxyAddresses(array $options, string $destinationHost, ?array $pinnedProxy): array
    {
        if (null === $this->proxyHost($options, $destinationHost)) {
            return [];
        }

        return null !== $pinnedProxy && $pinnedProxy['proxy'] === $options['proxy'] ? $pinnedProxy['addresses'] : $this->proxyAddresses($options, $destinationHost);
    }

    /**
     * The proxy URL with its host name replaced by the first address the guard
     * resolved and accepted for it, so the transport connects to that address
     * and never resolves the name again: a name rebound between the check and
     * the connection cannot send the request, nor its `Proxy-Authorization`,
     * to an address the guard refuses. An `https://` proxy keeps its name,
     * because its certificate is verified against that name; the connected
     * address is still checked when the connection is made.
     *
     * A proxy given as an IP literal is returned as it is.
     *
     * @param list<string> $addresses the answer of {@see ProxyResolvingDestinationGuardInterface::resolveProxy()}
     *
     * @return array{string, list<string>} the proxy URL for the transport and the addresses the connection to it may report
     *
     * @throws TransportException when the guard gave no address for the proxy
     */
    private function pinProxy(string $proxy, string $proxyHost, array $addresses): array
    {
        $url = str_contains($proxy, '://') ? $proxy : 'http://' . $proxy;

        if (false !== filter_var($proxyHost, \FILTER_VALIDATE_IP) || 'https' === strtolower((string) parse_url($url, \PHP_URL_SCHEME))) {
            return [$proxy, $addresses];
        }

        $address = null;

        foreach ($addresses as $candidate) {
            if (false !== filter_var($candidate, \FILTER_VALIDATE_IP)) {
                $address = $candidate;

                break;
            }
        }

        if (null === $address) {
            throw new TransportException(\sprintf('The destination guard gave no address for the proxy host "%s", so the connection to the proxy cannot be pinned.', $proxyHost));
        }

        $literal = false !== filter_var($address, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) ? '[' . $address . ']' : $address;
        $start = (int) strpos($url, '//') + 2;
        $authorityEnd = $start + strcspn($url, '/?#', $start);
        $at = strrpos(substr($url, $start, $authorityEnd - $start), '@');
        $hostStart = false === $at ? $start : $start + $at + 1;
        $hostLength = '[' === ($url[$hostStart] ?? '') ? (int) strpos($url, ']', $hostStart) + 1 - $hostStart : strcspn($url, ':', $hostStart, $authorityEnd - $hostStart);

        return [substr($url, 0, $hostStart) . $literal . substr($url, $hostStart + $hostLength), [$address]];
    }

    /**
     * @param list<string> $addresses printable addresses
     *
     * @return list<string> the valid ones in binary form
     */
    private function packed(array $addresses): array
    {
        $packed = [];

        foreach ($addresses as $address) {
            $binary = @inet_pton(trim($address, '[]'));

            if (false !== $binary) {
                $packed[] = $binary;
            }
        }

        return $packed;
    }

    /**
     * The host of the proxy in effect for this request (the factory default, a
     * `withOptions()` call or the request's own option), or null without one.
     *
     * The `no_proxy` option is honoured the way curl reads it: a destination it
     * names (a host or a domain suffix, or every host when the whole list is
     * `*`) is connected to directly, so it is pinned like any other. A `*` among
     * other entries matches no host.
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

        if ($this->guard instanceof ProxyResolvingDestinationGuardInterface) {
            $addresses = $this->guard->resolveProxy($host);
        } elseif (false !== filter_var($host, \FILTER_VALIDATE_IP)) {
            $addresses = [$host];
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

    /**
     * Whether the proxy URL names a SOCKS proxy that leaves name resolution to
     * the client (`socks4://`, `socks5://`): the destination is then resolved
     * here, so the pin still applies. `socks4a://`, `socks5h://` and HTTP
     * proxies resolve the destination themselves.
     */
    private function resolvesLocally(mixed $proxy): bool
    {
        if (!\is_string($proxy)) {
            return false;
        }

        $scheme = strtolower((string) strstr($proxy, '://', true));

        return 'socks4' === $scheme || 'socks5' === $scheme;
    }

    /**
     * The host of a URL with its percent-encoding decoded and lower-cased, as
     * the transport resolves it. A host that holds anything but letters,
     * digits, dots, hyphens and underscores once decoded (an IPv6 literal
     * aside, which holds no percent sign) is refused.
     *
     * @throws TransportException
     */
    private static function normalizeHost(string $host, string $url): string
    {
        if (!str_contains($host, '%')) {
            return $host;
        }

        $decoded = strtolower(rawurldecode($host));

        if (1 !== preg_match('/^[a-z0-9._-]+$/', $decoded)) {
            throw new TransportException(\sprintf('The host of "%s" is not a valid host name once its percent-encoding is decoded.', self::origin($url)));
        }

        return $decoded;
    }

    /**
     * A redirect target with its host normalized by {@see self::normalizeHost()}.
     *
     * @return array{string, string} the URL and its host
     *
     * @throws TransportException
     */
    private static function normalizeUrlHost(string $url): array
    {
        $host = (string) parse_url($url, \PHP_URL_HOST);
        $normalized = self::normalizeHost($host, $url);

        if ($normalized === $host) {
            return [$url, $host];
        }

        $start = strpos($url, '//');
        $end = strcspn($url, '/?#', false === $start ? 0 : $start + 2) + (false === $start ? 0 : $start + 2);
        $authority = substr($url, 0, $end);
        $at = strrpos($authority, '@');
        $offset = false === $at ? (false === $start ? 0 : $start + 2) : $at + 1;

        return [substr($url, 0, $offset) . $normalized . substr($url, $offset + \strlen($host)), $normalized];
    }

    /**
     * The hop whose answer goes to the caller, whatever its status.
     *
     * @param Closure(ChunkInterface, AsyncContext): Generator<int, ChunkInterface> $limited
     *
     * @return Closure(ChunkInterface, AsyncContext): Generator<int, ChunkInterface>
     */
    private static function lastHop(string $method, Closure $limited): Closure
    {
        return static function (ChunkInterface $chunk, AsyncContext $context) use ($method, $limited): Generator {
            if (null !== $chunk->getError()) {
                yield from self::unanswered($method, $chunk, $context);

                return;
            }

            if ($chunk->isFirst()) {
                $context->passthru($limited);
            }

            yield from $limited($chunk, $context);
        };
    }

    /**
     * An error that came before the status of the answer.
     *
     * @return Generator<int, ChunkInterface>
     *
     * @throws TransportExceptionInterface
     */
    private static function unanswered(string $method, ChunkInterface $chunk, AsyncContext $context): Generator
    {
        try {
            // True for a pause that the caller may still wait through; anything else is thrown.
            $chunk->isTimeout();
        } catch (TransportExceptionInterface $failure) {
            throw LostAnswer::failure($method, $failure, $context);
        }

        yield $chunk;
    }

    /**
     * Counts what the caller receives, already decompressed, and stops the
     * answer that passes the limit.
     *
     * @return Closure(ChunkInterface, AsyncContext): Generator<int, ChunkInterface>
     */
    private static function limitedTo(int $maxBytes): Closure
    {
        $received = 0;

        return static function (ChunkInterface $chunk, AsyncContext $context) use ($maxBytes, &$received): Generator {
            if (null === $chunk->getError() && $maxBytes < $received += \strlen($chunk->getContent())) {
                throw new AnswerTooLargeException(\sprintf('The answer of "%s" is larger than %d bytes. A call that expects a larger one says it in the option "extra.max_bytes".', self::origin((string) $context->getInfo('url')), $maxBytes));
            }

            yield $chunk;
        };
    }

    /**
     * @return list<string> the origins as {@see self::comparableOrigin()} writes them
     */
    private static function acceptedOrigins(mixed $origins): array
    {
        $accepted = [];

        foreach (\is_array($origins) ? $origins : [$origins] as $origin) {
            $parts = \is_string($origin) ? parse_url(strtolower($origin)) : false;
            $isName = 1 === preg_match('/^(?:[a-z0-9._\x80-\xFF-]+|\[[0-9a-f:.]+\])$/D', $parts['host'] ?? '');

            if (false === $parts || 'https' !== ($parts['scheme'] ?? '') || !$isName || [] !== array_diff_key($parts, ['scheme' => true, 'host' => true, 'port' => true])) {
                throw new InvalidArgumentException('The option "extra.redirect_origins" must be a list of addresses with the scheme and the whole name of the host only, such as "https://eu.api.example.org".');
            }

            $accepted[] = self::comparableOrigin($origin);
        }

        return $accepted;
    }

    private static function credentialInAddress(string $url): TransportException
    {
        return new TransportException(\sprintf('The address "%s" has a user or a password inside, and it would be written wherever the address is. Give them in the option "auth_basic".', self::origin($url)));
    }

    private static function isHttps(string $url): bool
    {
        return 'https' === strtolower((string) parse_url($url, \PHP_URL_SCHEME));
    }

    /**
     * The scheme, host and port of a URL, for a message: never its path,
     * query or credentials.
     */
    private static function origin(string $url): string
    {
        $parts = parse_url($url);

        if (false === $parts) {
            return '';
        }

        return ($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * The same text for each way to write one origin: `HTTPS://One.example.:443`
     * and `https://one.example`.
     */
    private static function comparableOrigin(string $url): string
    {
        $parts = parse_url(strtolower($url)) ?: [];
        $scheme = $parts['scheme'] ?? '';
        $port = $parts['port'] ?? (['http' => 80, 'https' => 443][$scheme] ?? 0);

        return $scheme . '://' . rtrim($parts['host'] ?? '', '.') . ':' . $port;
    }

    private function bypassesProxy(mixed $noProxy, string $destinationHost): bool
    {
        if (!\is_string($noProxy) || '' === trim($noProxy)) {
            return false;
        }

        // As curl reads it: `*` bypasses the proxy only as the whole list. A
        // `*` among other entries matches no host, so the proxy stays pinned.
        if ('*' === trim($noProxy)) {
            return true;
        }

        $destination = strtolower(trim($destinationHost, '[].'));

        foreach (explode(',', $noProxy) as $entry) {
            // A `*` here matches no host name.
            $entry = strtolower(trim($entry));
            $entry = ltrim($entry, '.');

            if ('' !== $entry && ($destination === $entry || str_ends_with($destination, '.' . $entry))) {
                return true;
            }
        }

        return false;
    }
}
