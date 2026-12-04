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
use Middag\Framework\Tests\Http\Client\Support\LocalServer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * FW-023: with a proxy active the destination URL host is still checked, the
 * `resolve` pin does not apply (the proxy resolves) and the connected address
 * equal to the proxy's own is accepted. A proxy never makes a private
 * destination reachable. A local server stands in as the proxy (plain HTTP
 * destinations are sent to it in absolute form).
 *
 * @internal
 */
#[CoversClass(GuardedHttpClient::class)]
#[CoversClass(DefaultDestinationGuard::class)]
#[CoversClass(HttpClientFactory::class)]
final class GuardedHttpClientProxyTest extends TestCase
{
    private LocalServer $proxy;

    protected function setUp(): void
    {
        $this->proxy = new LocalServer();

        if (!$this->proxy->start()) {
            self::markTestSkipped('proc_open is unavailable.');
        }
    }

    protected function tearDown(): void
    {
        $this->proxy->stop();
    }

    #[Test]
    public function aPublicDestinationThroughALoopbackProxyFromTheFactoryReachesTheProxy(): void
    {
        $client = HttpClientFactory::create(['proxy' => $this->proxyUrl()]);

        self::assertSame(200, $client->request('GET', 'http://93.184.216.34/ok')->getStatusCode());
        self::assertCount(1, $this->proxy->requests());
        self::assertStringContainsString('host=93.184.216.34', $this->proxy->requests()[0]);
    }

    #[Test]
    public function aPublicNameResolvedBySeamThroughTheProxyReachesTheProxyWithoutAPin(): void
    {
        $guard = new DefaultDestinationGuard(static fn (): array => ['93.184.216.34']);
        $client = (new GuardedHttpClient(HttpClient::create(), $guard))->withOptions(['proxy' => $this->proxyUrl()]);

        self::assertSame(200, $client->request('GET', 'http://public.example/ok')->getStatusCode());
        self::assertStringContainsString('host=public.example', $this->proxy->requests()[0]);
    }

    #[Test]
    public function aPerRequestProxyIsAcceptedToo(): void
    {
        $client = new GuardedHttpClient(HttpClient::create(), new DefaultDestinationGuard());

        self::assertSame(200, $client->request('GET', 'http://93.184.216.34/ok', ['proxy' => $this->proxyUrl()])->getStatusCode());
        self::assertCount(1, $this->proxy->requests());
    }

    #[Test]
    public function aPrivateDestinationThroughTheProxyIsRefusedBeforeAnyConnection(): void
    {
        $client = HttpClientFactory::create(['proxy' => $this->proxyUrl()]);

        foreach (['http://127.0.0.1/', 'http://169.254.169.254/latest/meta-data/', 'http://[::1]/', 'http://10.0.0.5/'] as $target) {
            try {
                $client->request('GET', $target)->getStatusCode();
                self::fail($target . ' must be refused.');
            } catch (TransportExceptionInterface) {
                // refused
            }
        }

        self::assertSame([], $this->proxy->requests(), 'A private destination reached the proxy.');
    }

    #[Test]
    public function aNameThatResolvesToAPrivateAddressThroughTheProxyIsRefused(): void
    {
        $guard = new DefaultDestinationGuard(static fn (): array => ['10.0.0.7']);
        $client = (new GuardedHttpClient(HttpClient::create(), $guard))->withOptions(['proxy' => $this->proxyUrl()]);

        $this->expectException(TransportExceptionInterface::class);

        try {
            $client->request('GET', 'http://internal.example/')->getStatusCode();
        } finally {
            self::assertSame([], $this->proxy->requests());
        }
    }

    #[Test]
    public function withoutAProxyTheLoopbackServerIsStillRefused(): void
    {
        $client = HttpClientFactory::create();

        $this->expectException(TransportExceptionInterface::class);

        $client->request('GET', $this->proxy->url('/ok'))->getStatusCode();
    }

    #[Test]
    public function aFactoryWithoutAProxyIgnoresAPerRequestProxyAndStillRefusesTheLoopbackServer(): void
    {
        $client = HttpClientFactory::create();

        try {
            $client->request('GET', 'http://127.0.0.1:' . $this->proxy->port() . '/ok', ['proxy' => $this->proxyUrl()])->getStatusCode();
            self::fail('The loopback destination must be refused.');
        } catch (TransportExceptionInterface) {
            self::assertSame([], $this->proxy->requests());
        }
    }

    private function proxyUrl(): string
    {
        return 'http://127.0.0.1:' . $this->proxy->port();
    }
}
