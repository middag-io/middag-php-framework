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
 * The checked address is the one the connection goes to, on the first request
 * and on every hop: the names below exist in no DNS, so a request that
 * succeeds against the loopback server connected through the `resolve` pin.
 *
 * @internal
 */
#[CoversClass(GuardedHttpClient::class)]
final class GuardedHttpClientPinsResolveOnEachHopTest extends TestCase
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
    public function theFirstRequestConnectsToThePinnedAddressNotToDns(): void
    {
        $guard = new ScriptedGuard(['first.pin.invalid' => '127.0.0.1']);
        $client = new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), $guard);

        $response = $client->request('GET', $this->server->url('/ok', 'first.pin.invalid'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['GET /ok host=first.pin.invalid:' . $this->server->port()], $this->server->requests());
    }

    #[Test]
    public function everyRedirectHopConnectsToItsOwnPinnedAddress(): void
    {
        $guard = new ScriptedGuard(['first.pin.invalid' => '127.0.0.1', 'second.pin.invalid' => '127.0.0.1', 'third.pin.invalid' => '127.0.0.1']);
        $client = new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), $guard);

        $second = $this->server->url('/redirect?to=' . rawurlencode($this->server->url('/ok', 'third.pin.invalid')), 'second.pin.invalid');
        $response = $client->request('GET', $this->server->url('/redirect?to=' . rawurlencode($second), 'first.pin.invalid'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['first.pin.invalid', 'second.pin.invalid', 'third.pin.invalid'], $guard->pinned);
        self::assertCount(3, $this->server->requests());
    }

    #[Test]
    public function theInnerClientReceivesOnlyThePinnedAddressInResolve(): void
    {
        $seen = [];
        $inner = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen[] = [$url, $options['resolve'] ?? null];

            return 1 === \count($seen)
                ? new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://hop2.example/next'])
                : new MockResponse('done');
        });
        $guard = new ScriptedGuard(['hop1.example' => '93.184.216.34', 'hop2.example' => '93.184.216.35']);
        $client = new GuardedHttpClient($inner, $guard);

        $client->request('GET', 'https://hop1.example/start', ['resolve' => ['hop1.example' => '127.0.0.1', 'other.example' => '127.0.0.1']])->getContent();

        self::assertSame([
            ['https://hop1.example/start', ['hop1.example' => '93.184.216.34']],
            ['https://hop2.example/next', ['hop2.example' => '93.184.216.35']],
        ], $seen);
    }

    #[Test]
    public function theDefaultGuardRefusesTheSecondPrivateAnswerOfTheSameName(): void
    {
        // DNS rebinding: the first answer is public, the next one for the same name is private.
        $answers = [['93.184.216.34'], ['10.0.0.7']];
        $guard = new DefaultDestinationGuard(static function () use (&$answers): array {
            return array_shift($answers) ?? [];
        });
        $seen = [];
        $inner = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen[] = $options['resolve'] ?? null;

            return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://rebind.example/again']);
        });
        $client = new GuardedHttpClient($inner, $guard);

        try {
            $client->request('GET', 'https://rebind.example/')->getStatusCode();
            self::fail('The rebound hop must be refused.');
        } catch (TransportExceptionInterface) {
            // expected
        }

        self::assertSame([['rebind.example' => '93.184.216.34']], $seen, 'The private answer was connected to.');
    }

    #[Test]
    public function aCallerResolveEntryIsReplacedByTheCheckedAddress(): void
    {
        $guard = new ScriptedGuard(['first.pin.invalid' => '127.0.0.1']);
        $client = new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), $guard);

        // The caller points the name at a private address; the guard's answer wins.
        $response = $client->request('GET', $this->server->url('/ok', 'first.pin.invalid'), ['resolve' => ['first.pin.invalid' => '10.255.255.1']]);

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function aGuardAnswerThatIsNotAnIpIsRefused(): void
    {
        $guard = (new ScriptedGuard())->overridePin(static fn (): string => 'not-an-ip');
        $client = new GuardedHttpClient(new MockHttpClient(new MockResponse('x')), $guard);

        $this->expectException(TransportExceptionInterface::class);

        $client->request('GET', 'https://name.example/')->getStatusCode();
    }

    #[Test]
    public function aGuardAnswerThatDiffersFromAnIpLiteralIsRefused(): void
    {
        $guard = (new ScriptedGuard())->overridePin(static fn (): string => '93.184.216.34');
        $client = new GuardedHttpClient(new MockHttpClient(new MockResponse('x')), $guard);

        $this->expectException(TransportExceptionInterface::class);

        $client->request('GET', 'https://127.0.0.1/')->getStatusCode();
    }
}
