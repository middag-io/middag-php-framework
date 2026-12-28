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
use Middag\Framework\Tests\Http\Client\Support\LocalServer;
use Middag\Framework\Tests\Http\Client\Support\RedirectsResolveClient;
use Middag\Framework\Tests\Http\Client\Support\ScriptedGuard;
use Middag\Framework\Tests\Http\Client\Support\TestCertificate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * The address the transport connected to goes back to the guard
 * (`primary_ip`), so a connection that differs from the checked address is
 * refused.
 *
 * @internal
 */
#[CoversClass(GuardedHttpClient::class)]
#[CoversClass(DefaultDestinationGuard::class)]
final class GuardedHttpClientAssertsConnectedIpTest extends TestCase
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
    public function theGuardReceivesThePrimaryIpOfARealConnection(): void
    {
        $guard = new ScriptedGuard(['first.pin.invalid' => '127.0.0.1']);
        $client = new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), $guard);

        $client->request('GET', $this->server->url('/ok', 'first.pin.invalid'))->getContent();

        self::assertSame(['127.0.0.1'], array_values(array_unique($guard->connected)));
    }

    #[Test]
    public function aConnectionToAnAddressTheGuardRefusesIsRefusedEvenWhenThePinWasPublic(): void
    {
        // The name is pinned to a public address, but the transport connects to the loopback server.
        $guard = new DefaultDestinationGuard(static fn (): array => ['93.184.216.34']);
        $client = new GuardedHttpClient(new RedirectsResolveClient(HttpClient::create(TestCertificate::trusted()), '127.0.0.1'), $guard);

        $this->expectException(TransportExceptionInterface::class);

        $client->request('GET', $this->server->url('/ok', 'public.example'))->getContent();
    }

    #[Test]
    public function aMockedPrimaryIpIsPassedToTheGuard(): void
    {
        $guard = new ScriptedGuard(['x.example' => '93.184.216.34']);
        $inner = new MockHttpClient(new MockResponse('body', ['primary_ip' => '93.184.216.34']));
        $client = new GuardedHttpClient($inner, $guard);

        $client->request('GET', 'https://x.example/')->getContent();

        self::assertContains('93.184.216.34', $guard->connected);
    }

    #[Test]
    public function aPrivatePrimaryIpFromTheTransportIsRefused(): void
    {
        $inner = new MockHttpClient(new MockResponse('body', ['primary_ip' => '10.0.0.9']));
        $client = new GuardedHttpClient($inner, new DefaultDestinationGuard(static fn (): array => ['93.184.216.34']));

        $this->expectException(TransportExceptionInterface::class);

        $client->request('GET', 'https://x.example/')->getContent();
    }
}
