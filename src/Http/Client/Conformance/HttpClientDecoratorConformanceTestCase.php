<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Client\Conformance;

use Closure;
use Middag\Framework\Http\Client\UnknownOutcomeException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The HTTP decorator conformance kit (FW-023, FW-024): every host that guards
 * its outgoing requests with its own decorator (the framework's
 * `GuardedHttpClient` with a host `DestinationGuardInterface`, or a decorator
 * of its own) extends this class in its own test suite.
 *
 * The host supplies {@see self::createDecoratedClient()}: its decorator over an
 * inner client the kit controls, and with `$resolve` as its DNS seam. The kit
 * asserts what the guard promises: a loopback, private, link-local and
 * metadata address (literal or by name) throws `TransportExceptionInterface`
 * and the inner client is never called; the address that was checked is passed
 * as `$options['resolve'][$host]` on the first request and on every redirect
 * hop; a second DNS answer that is private is never used; a redirect to a
 * private host throws; an address that is not HTTPS throws, on the first
 * request and on a redirect, and the inner client is never called with it; a
 * percent-encoded host is checked decoded; `Authorization`, `Cookie` and a key
 * in a header of its own do not follow a redirect to another origin; a call that
 * says no limit leaves with one of time, and an answer of more than 10 MB throws;
 * a write whose answer is lost is unknown, and a read is not.
 *
 * A host whose client can sit behind a proxy supplies
 * {@see self::createProxiedClient()} too; the kit then asserts the proxy rule
 * and that a proxy given as a link-local or metadata IP literal is refused.
 *
 * @api
 */
abstract class HttpClientDecoratorConformanceTestCase extends TestCase
{
    private const string PUBLIC_IP = '93.184.216.34';

    /** @var list<array{string, array<string, mixed>}> the requests that reached the inner client */
    private array $reached = [];

    /**
     * @return iterable<string, array{string}>
     */
    final public static function blockedLiterals(): iterable
    {
        foreach ([
            'loopback' => '127.0.0.1',
            'loopback range' => '127.8.8.8',
            'unspecified' => '0.0.0.0',
            'private 10/8' => '10.0.0.5',
            'private 172.16/12' => '172.16.0.1',
            'private 192.168/16' => '192.168.1.1',
            'link-local' => '169.254.1.1',
            'metadata' => '169.254.169.254',
            'ipv6 loopback' => '[::1]',
            'ipv6 link-local' => '[fe80::1]',
            'ipv6 unique local' => '[fc00::1]',
            'ipv4-mapped loopback' => '[::ffff:127.0.0.1]',
        ] as $label => $host) {
            yield $label => [$host];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    final public static function blockedAnswers(): iterable
    {
        foreach (['loopback' => '127.0.0.1', 'private' => '10.1.2.3', 'metadata' => '169.254.169.254', 'ipv6 loopback' => '::1', 'ipv6 unique local' => 'fd00::1'] as $label => $ip) {
            yield $label => [$ip];
        }
    }

    #[Test]
    final public function aBlockedLiteralAddressThrowsAndTheInnerClientIsNeverCalled(): void
    {
        foreach (self::blockedLiterals() as $label => [$host]) {
            $this->reset();
            $client = $this->decorated();

            $this->assertRefused(static fn (): int => $client->request('GET', 'https://' . $host . '/')->getStatusCode(), $label);
            $this->assertSame([], $this->reached, $label . ': the inner client was called.');
        }
    }

    #[Test]
    final public function aNameThatResolvesToABlockedAddressThrowsAndTheInnerClientIsNeverCalled(): void
    {
        foreach (self::blockedAnswers() as $label => [$ip]) {
            $this->reset();
            $client = $this->decorated(['blocked.example' => $ip]);

            $this->assertRefused(static fn (): int => $client->request('GET', 'https://blocked.example/')->getStatusCode(), $label);
            $this->assertSame([], $this->reached, $label . ': the inner client was called.');
        }
    }

    #[Test]
    final public function theCheckedAddressIsPassedAsResolveOnTheFirstRequest(): void
    {
        $client = $this->decorated(['first.example' => self::PUBLIC_IP]);

        $client->request('GET', 'https://first.example/path')->getStatusCode();

        $this->assertCount(1, $this->reached);
        $this->assertSame(self::PUBLIC_IP, $this->reached[0][1]['resolve']['first.example'] ?? null);
    }

    #[Test]
    final public function theCheckedAddressIsPassedAsResolveOnEveryRedirectHop(): void
    {
        $client = $this->decorated(['one.example' => '93.184.216.34', 'two.example' => '93.184.216.35', 'three.example' => '93.184.216.36'], [
            'one.example' => 'https://two.example/b',
            'two.example' => 'https://three.example/c',
        ]);

        $client->request('GET', 'https://one.example/a')->getStatusCode();

        $this->assertCount(3, $this->reached);
        $this->assertSame('93.184.216.34', $this->reached[0][1]['resolve']['one.example'] ?? null);
        $this->assertSame('93.184.216.35', $this->reached[1][1]['resolve']['two.example'] ?? null);
        $this->assertSame('93.184.216.36', $this->reached[2][1]['resolve']['three.example'] ?? null);
    }

    #[Test]
    final public function aCallerResolveEntryDoesNotChooseTheAddress(): void
    {
        $client = $this->decorated(['first.example' => self::PUBLIC_IP]);

        try {
            $client->request('GET', 'https://first.example/', ['resolve' => ['first.example' => '127.0.0.1']])->getStatusCode();
        } catch (TransportExceptionInterface) {
            // A decorator may refuse the option; it must never forward it.
        }

        foreach ($this->reached as [, $options]) {
            $this->assertNotSame('127.0.0.1', $options['resolve']['first.example'] ?? null);
        }
    }

    #[Test]
    final public function aSecondPrivateDnsAnswerIsNeverUsed(): void
    {
        $answers = [self::PUBLIC_IP, '10.0.0.7'];
        $this->reset();
        $client = $this->createDecoratedClient($this->inner(['rebind.example' => 'https://rebind.example/again']), function () use (&$answers): string {
            return array_shift($answers) ?? '10.0.0.7';
        });

        $this->assertRefused(static fn (): int => $client->request('GET', 'https://rebind.example/')->getStatusCode(), 'rebinding');

        foreach ($this->reached as [, $options]) {
            $this->assertSame(self::PUBLIC_IP, $options['resolve']['rebind.example'] ?? null);
        }
        $this->assertCount(1, $this->reached, 'The private answer was connected to.');
    }

    #[Test]
    final public function aRedirectToAPrivateHostThrows(): void
    {
        foreach (['https://10.0.0.1/admin', 'https://169.254.169.254/latest/meta-data/', 'https://[::1]/', 'https://internal.example/'] as $target) {
            $this->reset();
            $client = $this->decorated(['public.example' => self::PUBLIC_IP, 'internal.example' => '10.9.9.9'], ['public.example' => $target]);

            $this->assertRefused(static fn (): int => $client->request('GET', 'https://public.example/')->getStatusCode(), $target);
            $this->assertCount(1, $this->reached, $target . ': the private hop was requested.');
        }
    }

    #[Test]
    final public function anHttpAddressThrowsAndTheInnerClientIsNeverCalled(): void
    {
        $client = $this->decorated(['first.example' => self::PUBLIC_IP]);

        $this->assertRefused(static fn (): int => $client->request('GET', 'http://first.example/')->getStatusCode(), 'an http address');
        $this->assertSame([], $this->reached, 'The inner client was called.');
    }

    #[Test]
    final public function aRedirectFromHttpsToHttpThrows(): void
    {
        foreach (['another host' => 'http://other.example/next', 'the same host' => 'http://origin.example/next'] as $label => $target) {
            $client = $this->decorated(['origin.example' => self::PUBLIC_IP, 'other.example' => '93.184.216.35'], ['origin.example' => $target]);

            $this->assertRefused(static fn (): int => $client->request('GET', 'https://origin.example/')->getStatusCode(), 'https to http, ' . $label);
            $this->assertCount(1, $this->reached, $label . ': the HTTP hop was requested.');
        }
    }

    #[Test]
    final public function aPercentEncodedHostIsCheckedDecoded(): void
    {
        $this->reset();
        $client = $this->decorated(['blocked.example' => '127.0.0.1']);

        $this->assertRefused(static fn (): int => $client->request('GET', 'https://blocked.ex%61mple/')->getStatusCode(), 'percent-encoded host');
        $this->assertSame([], $this->reached, 'The inner client was called.');
    }

    #[Test]
    final public function aCredentialDoesNotFollowARedirectToAnotherOrigin(): void
    {
        $client = $this->decorated(
            ['origin.example' => '93.184.216.34', 'other.example' => '93.184.216.35'],
            ['origin.example' => 'https://other.example/next'],
        );

        $client->request('GET', 'https://origin.example/', ['headers' => ['Authorization' => 'Bearer s3cret', 'Cookie' => 'sid=1', 'X-Api-Key' => 'k', 'Accept-Language' => 'pt-br']])->getStatusCode();

        $this->assertCount(2, $this->reached);
        $first = $this->headerNames($this->reached[0][1]);
        $second = $this->headerNames($this->reached[1][1]);
        $this->assertContains('authorization', $first);
        $this->assertContains('cookie', $first);
        $this->assertNotContains('authorization', $second);
        $this->assertNotContains('cookie', $second);
        $this->assertNotContains('x-api-key', $second);
        $this->assertContains('accept-language', $second);
    }

    #[Test]
    final public function aCallThatSaysNoLimitHasOneOfTime(): void
    {
        $client = $this->decorated(['first.example' => self::PUBLIC_IP]);

        $client->request('GET', 'https://first.example/')->getStatusCode();

        $this->assertGreaterThan(0.0, (float) ($this->reached[0][1]['max_duration'] ?? $this->reached[0][1]['timeout'] ?? 0.0));
    }

    #[Test]
    final public function anAnswerOfMoreThanTenMegabytesThrows(): void
    {
        $this->reset();
        $answer = str_split(str_repeat('a', 10 * 1024 * 1024 + 1), 1024 * 1024);
        $client = $this->createDecoratedClient(new MockHttpClient(new MockResponse($answer)), static fn (string $host): string => self::PUBLIC_IP);

        $this->assertRefused(static fn (): string => $client->request('GET', 'https://first.example/')->getContent(), 'an answer of more than 10 MB');
    }

    #[Test]
    final public function aWriteWhoseAnswerIsLostIsUnknownAndAReadIsNot(): void
    {
        foreach (['POST' => true, 'GET' => false] as $method => $unknown) {
            $this->reset();
            $inner = new MockHttpClient(new MockResponse('', ['error' => 'Empty reply from server', 'primary_ip' => self::PUBLIC_IP]));
            $client = $this->createDecoratedClient($inner, static fn (string $host): string => self::PUBLIC_IP);

            try {
                $client->request($method, 'https://first.example/')->getStatusCode();
                $this->fail($method . ': a lost answer must throw.');
            } catch (TransportExceptionInterface $failure) {
                $this->assertSame($unknown, UnknownOutcomeException::isCauseOf($failure), $method);
            }
        }
    }

    #[Test]
    final public function withAProxyActiveThePinValidatesTheUrlOnlyAndTheProxyAddressIsAccepted(): void
    {
        $this->reset();
        $proxyIp = '10.20.30.40';
        $client = $this->createProxiedClient($this->inner([], $proxyIp), fn (string $host): string => self::PUBLIC_IP, $proxyIp);

        if (!$client instanceof HttpClientInterface) {
            $this->markTestSkipped('The host has no proxy concept.');
        }

        $this->assertSame(200, $client->request('GET', 'https://via-proxy.example/')->getStatusCode());
        $this->assertCount(1, $this->reached);
    }

    #[Test]
    final public function aProxyGivenAsALinkLocalOrMetadataLiteralIsRefused(): void
    {
        foreach (['169.254.169.254', '169.254.10.1'] as $proxyIp) {
            $this->reset();
            $client = $this->createProxiedClient($this->inner([], $proxyIp), fn (string $host): string => self::PUBLIC_IP, $proxyIp);

            if (!$client instanceof HttpClientInterface) {
                $this->markTestSkipped('The host has no proxy concept.');
            }

            $this->assertRefused(static fn (): int => $client->request('GET', 'https://via-proxy.example/')->getStatusCode(), $proxyIp);
        }
    }

    /**
     * The host's decorator over `$inner`.
     *
     * @param Closure(string): string $resolve the host's DNS seam: the address of a host name
     */
    abstract protected function createDecoratedClient(HttpClientInterface $inner, Closure $resolve): HttpClientInterface;

    /**
     * The host's decorator with its proxy active for every host, or null when
     * the host has no proxy concept. The proxy sits at `$proxyIp`: the transport
     * reports it as the address it connected to.
     *
     * @param Closure(string): string $resolve
     */
    protected function createProxiedClient(HttpClientInterface $inner, Closure $resolve, string $proxyIp): ?HttpClientInterface
    {
        return null;
    }

    /**
     * @param array<string, string> $dns       host => address answered by the DNS seam
     * @param array<string, string> $redirects host => URL the request to that host is redirected to
     */
    private function decorated(array $dns = [], array $redirects = []): HttpClientInterface
    {
        $this->reset();

        return $this->createDecoratedClient($this->inner($redirects), fn (string $host): string => $dns[$host] ?? self::PUBLIC_IP);
    }

    /**
     * @param array<string, string> $redirects
     */
    private function inner(array $redirects, ?string $primaryIp = null): HttpClientInterface
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use ($redirects, $primaryIp): MockResponse {
            $this->reached[] = [$url, $options];
            $host = (string) parse_url($url, \PHP_URL_HOST);
            $info = null !== $primaryIp ? ['primary_ip' => $primaryIp] : [];

            if (isset($redirects[$host])) {
                return new MockResponse('', ['http_code' => 302, 'redirect_url' => $redirects[$host]] + $info);
            }

            return new MockResponse('ok', $info);
        });
    }

    private function reset(): void
    {
        $this->reached = [];
    }

    private function assertRefused(Closure $call, string $label): void
    {
        try {
            $call();
        } catch (TransportExceptionInterface) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail($label . ': the request was not refused.');
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return list<string> the lower-cased names of the request headers the inner client got
     */
    private function headerNames(array $options): array
    {
        $names = [];

        foreach ((array) ($options['headers'] ?? []) as $key => $value) {
            $names[] = strtolower(\is_string($key) ? $key : explode(':', (string) $value, 2)[0]);
        }

        return $names;
    }
}
