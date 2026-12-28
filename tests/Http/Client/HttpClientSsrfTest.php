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

use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\Framework\Http\HttpClientFactory;
use Middag\Framework\Tests\Http\Client\Support\LocalProxy;
use Middag\Framework\Tests\Http\Client\Support\LocalServer;
use Middag\Framework\Tests\Http\Client\Support\TestCertificate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * The SSRF guarantee of the standalone client, by real HTTP: a loopback server
 * is running, and a refused request must never show in its log.
 *
 * @internal
 */
#[CoversClass(HttpClientFactory::class)]
#[CoversClass(GuardedHttpClient::class)]
final class HttpClientSsrfTest extends TestCase
{
    private LocalServer $server;

    protected function setUp(): void
    {
        $this->server = new LocalServer();

        if (!$this->server->start()) {
            self::markTestSkipped('proc_open is unavailable.');
        }
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        putenv('HTTPS_PROXY');
        putenv('https_proxy');
        unset($_SERVER['https_proxy']);
    }

    #[Test]
    #[DataProvider('privateHosts')]
    public function theDefaultClientRefusesAPrivateDestinationWithATransportException(string $host): void
    {
        $client = HttpClientFactory::create();

        $this->expectException(TransportExceptionInterface::class);

        // The loopback server listens on this port: a connection would show in its log.
        $client->request('GET', 'https://' . $host . ':' . $this->server->port() . '/ok')->getStatusCode();
    }

    #[Test]
    #[DataProvider('privateHosts')]
    public function aRefusedDestinationNeverReachesTheServer(string $host): void
    {
        $client = HttpClientFactory::create();

        try {
            $client->request('GET', 'https://' . $host . ':' . $this->server->port() . '/ok')->getStatusCode();
        } catch (TransportExceptionInterface) {
            // expected
        }

        self::assertSame([], $this->server->requests());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function privateHosts(): iterable
    {
        yield 'loopback' => ['127.0.0.1'];

        yield 'loopback range' => ['127.9.9.9'];

        yield 'localhost name' => ['localhost'];

        yield 'unspecified' => ['0.0.0.0'];

        yield 'rfc1918 10/8' => ['10.0.0.1'];

        yield 'rfc1918 172.16/12' => ['172.16.0.1'];

        yield 'rfc1918 192.168/16' => ['192.168.0.1'];

        yield 'metadata link-local' => ['169.254.169.254'];

        yield 'carrier-grade NAT' => ['100.64.0.1'];

        yield 'decimal ipv4' => ['2130706433'];

        yield 'octal ipv4' => ['0177.0.0.1'];

        yield 'hex ipv4' => ['0x7f.0.0.1'];

        yield 'short ipv4' => ['127.1'];

        yield 'ipv6 loopback' => ['[::1]'];

        yield 'ipv6 unspecified' => ['[::]'];

        yield 'ipv4-mapped loopback' => ['[::ffff:127.0.0.1]'];

        yield 'ipv4-mapped loopback hex' => ['[::ffff:7f00:1]'];

        yield 'ipv6 unique local' => ['[fc00::1]'];

        yield 'ipv6 unique local fd' => ['[fd00:ec2::254]'];

        yield 'ipv6 link-local' => ['[fe80::1]'];

        yield 'nat64 of loopback' => ['[64:ff9b::7f00:1]'];

        yield '6to4 of loopback' => ['[2002:7f00:1::1]'];
    }

    #[Test]
    public function theDefaultClientRefusesTheMetadataAddress(): void
    {
        $this->expectException(TransportExceptionInterface::class);

        HttpClientFactory::create()->request('GET', 'https://169.254.169.254/latest/meta-data/')->getStatusCode();
    }

    #[Test]
    public function theInternalHostThatIsNamedIsReached(): void
    {
        $client = HttpClientFactory::create(TestCertificate::trusted(), internalHost: '127.0.0.1');

        self::assertSame(200, $client->request('GET', $this->server->url('/ok'))->getStatusCode());
        self::assertSame(['GET /ok host=127.0.0.1:' . $this->server->port()], $this->server->requests());
    }

    /**
     * `localhost` and `127.0.0.1` are the same server, and only the first is named.
     */
    #[Test]
    public function namingOneInternalHostDoesNotOpenTheOthers(): void
    {
        $client = HttpClientFactory::create(TestCertificate::trusted(), internalHost: 'localhost');
        $other = $this->server->url('/ok');

        self::assertSame(200, $client->request('GET', $this->server->url('/ok', 'LocalHost'))->getStatusCode());

        foreach ([$other, $this->server->url('/redirect?to=' . rawurlencode($other), 'localhost')] as $url) {
            try {
                $client->request('GET', $url)->getStatusCode();
                self::fail('Only the named host may be reached.');
            } catch (TransportExceptionInterface $transportException) {
                self::assertStringContainsString('Host "127.0.0.1" is blocked', $transportException->getMessage());
            }
        }

        self::assertCount(2, $this->server->requests(), 'The named host and its redirect, and nothing else.');
    }

    #[Test]
    public function aBaseUriToAPrivateHostIsRefusedToo(): void
    {
        $client = HttpClientFactory::create(baseUri: $this->server->url(''));

        $this->expectException(TransportExceptionInterface::class);

        $client->request('GET', '/ok')->getStatusCode();
    }

    #[Test]
    public function aRelativeRedirectOfTheInternalHostIsFollowed(): void
    {
        $client = HttpClientFactory::create(TestCertificate::trusted(), internalHost: '127.0.0.1');

        $response = $client->request('GET', $this->server->url('/redirect?to=/ok'));

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function aCallerResolveOptionCannotRouteAroundTheGuard(): void
    {
        $client = HttpClientFactory::create();

        // A public-looking name forced onto the loopback by the caller.
        try {
            $client->request('GET', 'https://203.0.113.9.example.invalid:' . $this->server->port() . '/ok', [
                'resolve' => ['203.0.113.9.example.invalid' => '127.0.0.1'],
            ])->getStatusCode();
            self::fail('The request must not succeed.');
        } catch (TransportExceptionInterface) {
            // refused: the name does not resolve, or the guard replaced the pin
        }

        self::assertSame([], $this->server->requests());
    }

    #[Test]
    public function anEnvironmentProxyDoesNotBypassTheGuard(): void
    {
        $proxy = new LocalProxy($this->server);

        try {
            putenv('HTTPS_PROXY=http://127.0.0.1:' . $proxy->port());
            putenv('https_proxy=http://127.0.0.1:' . $proxy->port());
            $_SERVER['https_proxy'] = 'http://127.0.0.1:' . $proxy->port();

            try {
                HttpClientFactory::create()->request('GET', 'https://10.1.2.3/ok')->getStatusCode();
                self::fail('The destination must be refused.');
            } catch (TransportExceptionInterface) {
                // expected
            }

            self::assertSame([], $proxy->tunnels(), 'The request reached the proxy.');
        } finally {
            $proxy->stop();
        }
    }

    #[Test]
    public function theClientOfAnInternalHostIgnoresTheProxyOfTheEnvironment(): void
    {
        $proxy = new LocalProxy($this->server);

        try {
            putenv('HTTPS_PROXY=http://127.0.0.1:' . $proxy->port());
            putenv('https_proxy=http://127.0.0.1:' . $proxy->port());
            $_SERVER['https_proxy'] = 'http://127.0.0.1:' . $proxy->port();

            $status = HttpClientFactory::create(TestCertificate::trusted(), internalHost: '127.0.0.1')->request('GET', $this->server->url('/ok'))->getStatusCode();

            self::assertSame(200, $status);
            self::assertSame([], $proxy->tunnels(), 'The environment proxy was used.');
            self::assertCount(1, $this->server->requests());
        } finally {
            $proxy->stop();
        }
    }

    #[Test]
    public function aPlainSymfonyClientWouldUseTheEnvironmentProxy(): void
    {
        // Control: the proxy variable is honoured by Symfony itself, so the test above proves the factory's no_proxy.
        $proxy = new LocalProxy($this->server);

        try {
            $_SERVER['https_proxy'] = 'http://127.0.0.1:' . $proxy->port();
            HttpClient::create(TestCertificate::trusted())->request('GET', $this->server->url('/ok'))->getStatusCode();

            self::assertNotSame([], $proxy->tunnels());
        } finally {
            $proxy->stop();
        }
    }
}
