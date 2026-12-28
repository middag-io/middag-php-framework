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

use Middag\Framework\Http\Client\DefaultDestinationGuard;
use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\Framework\Http\HttpClientFactory;
use Middag\Framework\Tests\Http\Client\Support\LocalProxy;
use Middag\Framework\Tests\Http\Client\Support\LocalServer;
use Middag\Framework\Tests\Http\Client\Support\ServerProcess;
use Middag\Framework\Tests\Http\Client\Support\TestCertificate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * FW-023: with a proxy active the destination URL host is still checked, the
 * `resolve` pin does not apply (the proxy resolves), a proxy name is connected
 * to at the address the guard checked before the request, and the connected
 * address equal to that one is accepted. A proxy never makes a private
 * destination reachable. The proxy speaks plain HTTP, and the destination
 * behind it speaks TLS, as the rule of HTTPS is of the destination.
 *
 * @internal
 */
#[CoversClass(GuardedHttpClient::class)]
#[CoversClass(DefaultDestinationGuard::class)]
#[CoversClass(HttpClientFactory::class)]
final class GuardedHttpClientProxyTest extends TestCase
{
    private LocalServer $server;

    private LocalProxy $proxy;

    protected function setUp(): void
    {
        $this->server = new LocalServer();

        if (!$this->server->start()) {
            self::markTestSkipped('proc_open is unavailable.');
        }

        $this->proxy = new LocalProxy($this->server);
    }

    protected function tearDown(): void
    {
        if (isset($this->proxy)) {
            $this->proxy->stop();
        }

        $this->server->stop();
    }

    #[Test]
    public function aPublicDestinationThroughALoopbackProxyFromTheFactoryReachesTheProxy(): void
    {
        $client = HttpClientFactory::create(['proxy' => $this->proxy->url()] + TestCertificate::trusted());

        self::assertSame(200, $client->request('GET', 'https://93.184.216.34/ok')->getStatusCode());
        self::assertCount(1, $this->proxy->tunnels());
        self::assertStringContainsString('CONNECT 93.184.216.34:443', $this->proxy->tunnels()[0]);
    }

    #[Test]
    public function aPublicNameResolvedBySeamThroughTheProxyReachesTheProxyWithoutAPin(): void
    {
        $guard = new DefaultDestinationGuard(static fn (): array => ['93.184.216.34']);
        $client = (new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), $guard))->withOptions(['proxy' => $this->proxy->url()]);

        self::assertSame(200, $client->request('GET', 'https://public.example/ok')->getStatusCode());
        self::assertStringContainsString('CONNECT public.example:443', $this->proxy->tunnels()[0]);
    }

    #[Test]
    public function aPerRequestProxyIsAcceptedToo(): void
    {
        $client = new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), new DefaultDestinationGuard());

        self::assertSame(200, $client->request('GET', 'https://93.184.216.34/ok', ['proxy' => $this->proxy->url()])->getStatusCode());
        self::assertCount(1, $this->proxy->tunnels());
    }

    #[Test]
    public function aPrivateDestinationThroughTheProxyIsRefusedBeforeAnyConnection(): void
    {
        $client = HttpClientFactory::create(['proxy' => $this->proxy->url()] + TestCertificate::trusted());

        foreach (['https://127.0.0.1/', 'https://169.254.169.254/latest/meta-data/', 'https://[::1]/', 'https://10.0.0.5/'] as $target) {
            try {
                $client->request('GET', $target)->getStatusCode();
                self::fail($target . ' must be refused.');
            } catch (TransportExceptionInterface) {
                // refused
            }
        }

        self::assertSame([], $this->proxy->tunnels(), 'A private destination reached the proxy.');
    }

    #[Test]
    public function aNameThatResolvesToAPrivateAddressThroughTheProxyIsRefused(): void
    {
        $guard = new DefaultDestinationGuard(static fn (): array => ['10.0.0.7']);
        $client = (new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), $guard))->withOptions(['proxy' => $this->proxy->url()]);

        $this->expectException(TransportExceptionInterface::class);

        try {
            $client->request('GET', 'https://internal.example/')->getStatusCode();
        } finally {
            self::assertSame([], $this->proxy->tunnels());
        }
    }

    #[Test]
    public function withoutAProxyTheLoopbackServerIsStillRefused(): void
    {
        $client = HttpClientFactory::create();

        $this->expectException(TransportExceptionInterface::class);

        $client->request('GET', $this->server->url('/ok'))->getStatusCode();
    }

    #[Test]
    public function aFactoryWithoutAProxyIgnoresAPerRequestProxyAndStillRefusesTheLoopbackServer(): void
    {
        $client = HttpClientFactory::create();

        try {
            $client->request('GET', $this->server->url('/ok'), ['proxy' => $this->proxy->url()])->getStatusCode();
            self::fail('The loopback destination must be refused.');
        } catch (TransportExceptionInterface) {
            self::assertSame([], $this->proxy->tunnels());
        }
    }

    #[Test]
    public function aProxyNameIsReachedThroughTheAddressOfTheGuardSeam(): void
    {
        $calls = 0;
        $guard = new DefaultDestinationGuard(static function (string $host) use (&$calls): array {
            if ('localhost' === $host) {
                ++$calls;

                return ['127.0.0.1', '::1'];
            }

            return ['93.184.216.34'];
        });
        $client = (new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), $guard))->withOptions(['proxy' => 'http://localhost:' . $this->proxy->port()]);

        // The transport connects to the address the seam gave for the proxy name, never to its own lookup.
        self::assertSame(200, $client->request('GET', 'https://public.example/ok')->getStatusCode());
        self::assertGreaterThanOrEqual(1, $calls);
    }

    #[Test]
    public function aProxyNameIsConnectedToAtTheAddressTheGuardCheckedEvenWhenItIsReboundLater(): void
    {
        // The name has no DNS record: only the guard's answer can reach the
        // proxy. The first answer passes the proxy policy; every later answer
        // is the cloud metadata address. The transport must connect to the
        // first, never resolve the name itself or ask again.
        $proxyLookups = 0;
        $guard = new DefaultDestinationGuard(static function (string $host) use (&$proxyLookups): array {
            if ('proxy.invalid' === $host) {
                return 1 === ++$proxyLookups ? ['127.0.0.1'] : ['169.254.169.254'];
            }

            return ['93.184.216.34'];
        });
        $client = (new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), $guard))->withOptions(['proxy' => 'http://user:secret@proxy.invalid:' . $this->proxy->port()]);

        self::assertSame(200, $client->request('GET', 'https://public.example/ok')->getStatusCode());
        self::assertCount(1, $this->proxy->tunnels(), 'the request reached the proxy at the checked address');
        self::assertSame(1, $proxyLookups, 'the proxy name is resolved once, before the connection');
    }

    #[Test]
    public function aProxyNameThatResolvesToAnAddressNoProxyCanSitAtIsRefusedBeforeAnyConnection(): void
    {
        $guard = new DefaultDestinationGuard(static fn (string $host): array => 'proxy.invalid' === $host ? ['169.254.169.254'] : ['93.184.216.34']);
        $client = (new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), $guard))->withOptions(['proxy' => 'http://proxy.invalid:' . $this->proxy->port()]);

        try {
            $client->request('GET', 'https://public.example/ok');
            self::fail('A proxy name that resolves to the metadata address must be refused.');
        } catch (TransportExceptionInterface) {
            self::assertSame([], $this->proxy->tunnels());
        }
    }

    #[Test]
    public function theProxyNameIsResolvedBeforeTheConnectionEvenWhenNoneIsMade(): void
    {
        $closedPort = ServerProcess::freePort();

        $proxyLookups = 0;
        $guard = new DefaultDestinationGuard(static function (string $host) use (&$proxyLookups): array {
            if ('localhost' === $host) {
                ++$proxyLookups;

                return ['127.0.0.1'];
            }

            return ['93.184.216.34'];
        });
        $client = (new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), $guard))->withOptions(['proxy' => 'http://localhost:' . $closedPort]);

        try {
            $client->request('GET', 'https://public.example/ok')->getStatusCode();
            self::fail('The proxy refuses the connection.');
        } catch (TransportExceptionInterface) {
            // expected
        }

        self::assertSame(1, $proxyLookups, 'The proxy name passes the guard once per request, before the transport connects.');
    }
}
