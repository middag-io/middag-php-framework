<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Client;

use Middag\Framework\Http\HttpClientFactory;
use Middag\Framework\Tests\Http\Client\Support\LocalServer;
use Middag\Framework\Tests\Http\Client\Support\TestCertificate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Failures are Symfony's: transport and refusal throw
 * `TransportExceptionInterface`, a 4xx or 5xx throws when the content is read,
 * and nothing returns null or a decoded error body.
 *
 * @internal
 */
#[CoversClass(HttpClientFactory::class)]
final class FailureRulesAreSymfonyRulesTest extends TestCase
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
    }

    #[Test]
    public function aRefusedDestinationThrowsATransportException(): void
    {
        $this->expectException(TransportExceptionInterface::class);

        HttpClientFactory::create()->request('GET', $this->server->url('/ok'));
    }

    #[Test]
    public function aConnectionFailureThrowsATransportException(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        $client = HttpClientFactory::create(TestCertificate::trusted(), internalHost: '127.0.0.1');

        $this->expectException(TransportExceptionInterface::class);

        $client->request('GET', 'https://' . $name . '/')->getStatusCode();
    }

    #[Test]
    public function aClientErrorStatusThrowsAtGetContent(): void
    {
        $response = HttpClientFactory::create(TestCertificate::trusted(), internalHost: '127.0.0.1')->request('GET', $this->server->url('/status/404'));

        self::assertSame(404, $response->getStatusCode());
        $this->expectException(ClientExceptionInterface::class);

        $response->getContent();
    }

    #[Test]
    public function aServerErrorStatusThrowsAtGetContent(): void
    {
        $response = HttpClientFactory::create(TestCertificate::trusted(), internalHost: '127.0.0.1')->request('GET', $this->server->url('/status/500'));

        $this->expectException(ServerExceptionInterface::class);

        $response->getContent();
    }

    #[Test]
    public function getContentWithoutThrowingReturnsTheErrorBody(): void
    {
        $response = HttpClientFactory::create(TestCertificate::trusted(), internalHost: '127.0.0.1')->request('GET', $this->server->url('/status/404'));

        self::assertSame('status 404', $response->getContent(false));
    }

    #[Test]
    public function theGuardedStackThrowsTheSameWayForAnErrorStatus(): void
    {
        $guarded = HttpClientFactory::create();

        // The loopback server is private, so the guarded stack refuses it before any status exists.
        $this->expectException(TransportExceptionInterface::class);

        $guarded->request('GET', $this->server->url('/status/404'))->getContent();
    }
}
