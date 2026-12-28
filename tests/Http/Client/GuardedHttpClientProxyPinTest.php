<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Client;

use Middag\Framework\Http\Client\DestinationGuardInterface;
use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\Framework\Http\Client\ProxyResolvingDestinationGuardInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * A proxy given by name reaches the transport as the address the guard
 * resolved and accepted for it, before any connection: the transport never
 * resolves the name again, so a name rebound after the check cannot carry
 * the request, nor its proxy credentials, to a refused address.
 *
 * @internal
 */
#[CoversClass(GuardedHttpClient::class)]
final class GuardedHttpClientProxyPinTest extends TestCase
{
    /**
     * @param list<string> $answers
     */
    #[Test]
    #[DataProvider('pinnedProxies')]
    public function theTransportGetsTheProxyAtTheCheckedAddress(string $proxy, array $answers, string $expected): void
    {
        $guard = $this->guard($answers);

        self::assertSame($expected, $this->sentProxy($guard, $proxy));
        self::assertSame(['proxy.example'], $guard->lookups, 'the name is resolved once, before the request is sent');
    }

    /**
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function pinnedProxies(): iterable
    {
        yield 'http with port' => ['http://proxy.example:3128', ['10.0.0.9'], 'http://10.0.0.9:3128'];

        yield 'credentials are kept' => ['http://user:p%40ss@proxy.example:3128', ['10.0.0.9'], 'http://user:p%40ss@10.0.0.9:3128'];

        yield 'no port' => ['http://proxy.example', ['10.0.0.9'], 'http://10.0.0.9'];

        yield 'no scheme' => ['proxy.example:3128', ['10.0.0.9'], 'http://10.0.0.9:3128'];

        yield 'socks5h' => ['socks5h://proxy.example:1080', ['10.0.0.9'], 'socks5h://10.0.0.9:1080'];

        yield 'IPv6 is bracketed' => ['http://proxy.example:3128', ['fd00::9'], 'http://[fd00::9]:3128'];

        yield 'the first address wins' => ['http://proxy.example:3128', ['10.0.0.9', '10.0.0.10'], 'http://10.0.0.9:3128'];

        yield 'a non-address answer is skipped' => ['http://proxy.example:3128', ['not-an-ip', '10.0.0.10'], 'http://10.0.0.10:3128'];
    }

    #[Test]
    public function anHttpsProxyKeepsItsNameForTheCertificateCheckAndStillPassesTheGuard(): void
    {
        $guard = $this->guard(['10.0.0.9']);

        self::assertSame('https://proxy.example:3129', $this->sentProxy($guard, 'https://proxy.example:3129'));
        self::assertSame(['proxy.example'], $guard->lookups);
    }

    #[Test]
    public function aProxyNameTheGuardGivesNoAddressForIsRefusedBeforeAnyRequest(): void
    {
        $sent = 0;
        $inner = new MockHttpClient(static function () use (&$sent): MockResponse {
            ++$sent;

            return new MockResponse('ok');
        });
        $client = new GuardedHttpClient($inner, $this->guard([]));

        try {
            $client->request('GET', 'https://public.example/', ['proxy' => 'http://proxy.example:3128']);
            self::fail('A proxy without an address must be refused.');
        } catch (TransportExceptionInterface $transportException) {
            self::assertStringContainsString('proxy.example', $transportException->getMessage());
        }

        self::assertSame(0, $sent);
    }

    #[Test]
    public function aDestinationTheNoProxyListNamesIsNotProxiedAndTheProxyIsNotResolved(): void
    {
        $guard = $this->guard(['10.0.0.9']);

        self::assertSame('http://proxy.example:3128', $this->sentProxy($guard, 'http://proxy.example:3128', 'public.example'));
        self::assertSame([], $guard->lookups);
    }

    #[Test]
    public function everyRedirectHopKeepsThePinnedProxy(): void
    {
        $proxies = [];
        $inner = new MockHttpClient(static function (string $method, string $url, array $options) use (&$proxies): MockResponse {
            $proxies[] = $options['proxy'] ?? null;

            return str_contains($url, 'first.example')
                ? new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://second.example/', 'response_headers' => ['Location: https://second.example/']])
                : new MockResponse('ok');
        });
        $guard = $this->guard(['10.0.0.9']);

        (new GuardedHttpClient($inner, $guard))->request('GET', 'https://first.example/', ['proxy' => 'http://proxy.example:3128'])->getContent();

        self::assertSame(['http://10.0.0.9:3128', 'http://10.0.0.9:3128'], $proxies);
        self::assertSame(['proxy.example'], $guard->lookups, 'the hop goes through the address already checked');
    }

    #[Test]
    public function theConnectionToThePinnedAddressIsTheProxysAndIsNotAskedAgain(): void
    {
        $guard = $this->guard(['10.0.0.9']);
        $inner = new MockHttpClient(new MockResponse('ok', ['primary_ip' => '10.0.0.9']));

        self::assertSame('ok', (new GuardedHttpClient($inner, $guard))->request('GET', 'https://public.example/', ['proxy' => 'http://proxy.example:3128'])->getContent());
        self::assertSame(['proxy.example'], $guard->lookups);
        self::assertSame([], $guard->connected, 'the proxy address is not checked as a destination');
    }

    #[Test]
    public function aConnectionToAnyOtherAddressIsCheckedAsADestination(): void
    {
        $guard = $this->guard(['10.0.0.9', '10.0.0.10']);
        $inner = new MockHttpClient(new MockResponse('ok', ['primary_ip' => '10.0.0.10']));

        try {
            (new GuardedHttpClient($inner, $guard))->request('GET', 'https://public.example/', ['proxy' => 'http://proxy.example:3128'])->getContent();
            self::fail('Only the pinned address is the proxy.');
        } catch (TransportExceptionInterface) {
            self::assertSame(['10.0.0.10'], $guard->connected);
        }
    }

    #[Test]
    public function aStarAmongOtherNoProxyEntriesKeepsTheProxyPinnedAsCurlDoes(): void
    {
        $guard = $this->guard(['10.0.0.9']);

        self::assertSame('http://10.0.0.9:3128', $this->sentProxy($guard, 'http://proxy.example:3128', 'localhost, *'));
        self::assertSame(['proxy.example'], $guard->lookups);
    }

    #[Test]
    public function aStarAsTheWholeNoProxyListBypassesTheProxy(): void
    {
        $guard = $this->guard(['10.0.0.9']);

        self::assertSame('http://proxy.example:3128', $this->sentProxy($guard, 'http://proxy.example:3128', ' * '));
        self::assertSame([], $guard->lookups);
    }

    #[Test]
    public function aRedirectFromADirectHopToAProxiedOneAcceptsThePinnedProxyOnConnect(): void
    {
        // The first hop bypasses the proxy, the redirect goes through it: the
        // connection the redirect makes is the pinned proxy's, not a destination.
        $inner = new MockHttpClient(static fn (string $method, string $url): MockResponse => str_contains($url, 'direct.example')
            ? new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://public.example/', 'primary_ip' => '93.184.216.34'])
            : new MockResponse('ok', ['primary_ip' => '10.0.0.9']));
        $guard = $this->guard(['10.0.0.9'], connectedIsRefused: false);

        $content = (new GuardedHttpClient($inner, $guard))->request('GET', 'https://direct.example/', ['proxy' => 'http://proxy.example:3128', 'no_proxy' => 'direct.example'])->getContent();

        self::assertSame('ok', $content);
        self::assertSame(['proxy.example'], $guard->lookups, 'resolved once, when the redirect first used the proxy');
        self::assertSame(['93.184.216.34'], $guard->connected, 'only the direct hop is checked as a destination');
    }

    #[Test]
    public function aProxyNameIsRefusedWithAGuardThatCannotResolveAProxy(): void
    {
        $sent = 0;
        $inner = new MockHttpClient(static function () use (&$sent): MockResponse {
            ++$sent;

            return new MockResponse('ok');
        });
        $guard = new class implements DestinationGuardInterface {
            public function pin(string $host, string $url): string
            {
                return '93.184.216.34';
            }

            public function assertConnected(string $ip, string $url): void {}
        };

        try {
            (new GuardedHttpClient($inner, $guard))->request('GET', 'https://public.example/', ['proxy' => 'http://proxy.example:3128']);
            self::fail('A proxy name needs a guard that resolves it.');
        } catch (TransportExceptionInterface $transportException) {
            self::assertStringContainsString('proxy.example', $transportException->getMessage());
        }

        self::assertSame(0, $sent);
        self::assertSame('ok', (new GuardedHttpClient($inner, $guard))->request('GET', 'https://public.example/', ['proxy' => 'http://10.0.0.9:3128'])->getContent(), 'an IP literal is accepted');
    }

    private function sentProxy(ProxyResolvingDestinationGuardInterface $guard, string $proxy, ?string $noProxy = null): ?string
    {
        $sent = null;
        $inner = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = $options['proxy'] ?? null;

            return new MockResponse('ok');
        });
        $options = ['proxy' => $proxy] + (null === $noProxy ? [] : ['no_proxy' => $noProxy]);

        (new GuardedHttpClient($inner, $guard))->request('GET', 'https://public.example/', $options)->getContent();

        return $sent;
    }

    /**
     * @param list<string> $answers the addresses of any proxy name
     */
    private function guard(array $answers, bool $connectedIsRefused = true): object
    {
        return new class($answers, $connectedIsRefused) implements ProxyResolvingDestinationGuardInterface {
            /** @var list<string> the proxy names looked up */
            public array $lookups = [];

            /**
             * @param list<string> $answers
             */
            public function __construct(private readonly array $answers, private readonly bool $connectedIsRefused) {}

            public function pin(string $host, string $url): string
            {
                return '93.184.216.34';
            }

            /** @var list<string> the connected addresses checked as a destination */
            public array $connected = [];

            public function assertConnected(string $ip, string $url): void
            {
                $this->connected[] = $ip;

                if (!$this->connectedIsRefused) {
                    return;
                }

                throw new TransportException(\sprintf('The connected address "%s" is blocked.', $ip));
            }

            /**
             * Like the host adapters, it answers only for the configured
             * proxy name: the pinned address is never asked about.
             */
            public function resolveProxy(string $host): array
            {
                if ('proxy.example' !== $host) {
                    throw new TransportException(\sprintf('"%s" is not the configured proxy.', $host));
                }

                $this->lookups[] = $host;

                return $this->answers;
            }
        };
    }
}
