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

use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\Framework\Tests\Http\Client\Support\LocalServer;
use Middag\Framework\Tests\Http\Client\Support\ScriptedGuard;
use Middag\Framework\Tests\Http\Client\Support\TestCertificate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;

/**
 * The redirect rules of the guarded client are Symfony's, proven against a real
 * server that echoes the request it got.
 *
 * @internal
 */
#[CoversClass(GuardedHttpClient::class)]
final class GuardedHttpClientRedirectSemanticsTest extends TestCase
{
    private LocalServer $server;

    private GuardedHttpClient $client;

    protected function setUp(): void
    {
        $this->server = new LocalServer();

        if (!$this->server->start()) {
            self::markTestSkipped('proc_open is unavailable.');
        }

        $this->client = new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), new ScriptedGuard([
            'origin.pin.invalid' => '127.0.0.1',
            'other.pin.invalid' => '127.0.0.1',
        ]));
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    #[Test]
    #[DataProvider('methodRules')]
    public function theMethodFollowsSymfonyRules(string $method, int $code, string $expected): void
    {
        if ('HEAD' === $method) {
            $this->client->request('HEAD', $this->server->url('/redirect?code=303&to=' . rawurlencode($this->server->url('/echo', 'origin.pin.invalid')), 'origin.pin.invalid'))->getStatusCode();
            self::assertSame('HEAD /echo host=origin.pin.invalid:' . $this->server->port(), $this->server->requests()[1]);

            return;
        }

        $echo = $this->followed($method, $code, ['body' => 'payload']);

        self::assertSame($expected, $echo['method']);
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function methodRules(): iterable
    {
        yield '303 turns POST into GET' => ['POST', 303, 'GET'];

        yield '303 turns PUT into GET' => ['PUT', 303, 'GET'];

        yield '303 keeps HEAD' => ['HEAD', 303, 'HEAD'];

        yield '301 turns POST into GET' => ['POST', 301, 'GET'];

        yield '302 turns POST into GET' => ['POST', 302, 'GET'];

        yield '301 keeps PUT' => ['PUT', 301, 'PUT'];

        yield '307 keeps POST' => ['POST', 307, 'POST'];

        yield '308 keeps POST' => ['POST', 308, 'POST'];
    }

    #[Test]
    public function whenTheMethodTurnsIntoGetTheBodyAndItsHeadersGo(): void
    {
        $echo = $this->followed('POST', 303, ['body' => 'payload', 'headers' => ['Content-Type' => 'text/plain', 'X-Keep' => 'yes']]);

        self::assertSame('GET', $echo['method']);
        self::assertSame('', $echo['body']);
        self::assertArrayNotHasKey('content-type', $echo['headers']);
        self::assertArrayNotHasKey('content-length', $echo['headers']);
        self::assertArrayNotHasKey('transfer-encoding', $echo['headers']);
        self::assertSame('yes', $echo['headers']['x-keep']);
    }

    #[Test]
    public function aMethodPreservingRedirectKeepsTheBody(): void
    {
        $echo = $this->followed('POST', 307, ['body' => 'payload', 'headers' => ['Content-Type' => 'text/plain']]);

        self::assertSame('POST', $echo['method']);
        self::assertSame('payload', $echo['body']);
    }

    #[Test]
    public function credentialHeadersDoNotFollowARedirectToAnotherOrigin(): void
    {
        $echo = $this->followed('GET', 302, ['headers' => ['Authorization' => 'Bearer s3cret', 'Cookie' => 'sid=1', 'X-Api-Key' => 'k', 'Accept-Language' => 'pt-br']], 'other.pin.invalid');

        self::assertArrayNotHasKey('authorization', $echo['headers']);
        self::assertArrayNotHasKey('cookie', $echo['headers']);
        self::assertArrayNotHasKey('x-api-key', $echo['headers']);
        self::assertSame('pt-br', $echo['headers']['accept-language']);
    }

    #[Test]
    public function credentialOptionsDoNotFollowARedirectToAnotherOrigin(): void
    {
        $echo = $this->followed('GET', 302, ['auth_bearer' => 's3cret'], 'other.pin.invalid');
        self::assertArrayNotHasKey('authorization', $echo['headers']);

        $echo = $this->followed('GET', 302, ['auth_basic' => 'user:pass'], 'other.pin.invalid');
        self::assertArrayNotHasKey('authorization', $echo['headers']);
    }

    #[Test]
    public function aDifferentPortIsAnotherOrigin(): void
    {
        $second = new LocalServer();
        self::assertTrue($second->start());

        try {
            $to = $second->url('/echo', 'origin.pin.invalid');
            $echo = $this->client->request('GET', $this->server->url('/redirect?to=' . rawurlencode($to), 'origin.pin.invalid'), ['headers' => ['Authorization' => 'Bearer s3cret']])->toArray();

            self::assertArrayNotHasKey('authorization', $echo['headers']);
        } finally {
            $second->stop();
        }
    }

    #[Test]
    public function credentialHeadersFollowARedirectWithinTheSameOrigin(): void
    {
        $echo = $this->followed('GET', 302, ['headers' => ['Authorization' => 'Bearer s3cret', 'Cookie' => 'sid=1', 'X-Api-Key' => 'k']]);

        self::assertSame('Bearer s3cret', $echo['headers']['authorization']);
        self::assertSame('sid=1', $echo['headers']['cookie']);
        self::assertSame('k', $echo['headers']['x-api-key']);
    }

    #[Test]
    public function maxRedirectsZeroFollowsNothing(): void
    {
        $response = $this->client->request('GET', $this->server->url('/redirect?to=' . rawurlencode($this->server->url('/echo', 'origin.pin.invalid')), 'origin.pin.invalid'), ['max_redirects' => 0]);

        self::assertSame(302, $response->getStatusCode());
        self::assertCount(1, $this->server->requests());
    }

    #[Test]
    public function moreHopsThanMaxRedirectsStopTheLoop(): void
    {
        $third = $this->server->url('/ok', 'origin.pin.invalid');
        $second = $this->server->url('/redirect?to=' . rawurlencode($third), 'origin.pin.invalid');
        $first = $this->server->url('/redirect?to=' . rawurlencode($second), 'origin.pin.invalid');

        $response = $this->client->request('GET', $this->server->url('/redirect?to=' . rawurlencode($first), 'origin.pin.invalid'), ['max_redirects' => 2]);

        self::assertSame(302, $response->getStatusCode());
        self::assertCount(3, $this->server->requests(), 'The request plus two hops.');
    }

    #[Test]
    public function aRedirectChainWithinTheLimitIsFollowedToTheEnd(): void
    {
        $second = $this->server->url('/redirect?to=' . rawurlencode($this->server->url('/ok', 'origin.pin.invalid')), 'origin.pin.invalid');

        $response = $this->client->request('GET', $this->server->url('/redirect?to=' . rawurlencode($second), 'origin.pin.invalid'), ['max_redirects' => 2]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, $response->getInfo('redirect_count'));
    }

    /**
     * @return array{method: string, headers: array<string, string>, body: string}
     */
    private function followed(string $method, int $code, array $options, string $targetHost = 'origin.pin.invalid'): array
    {
        $to = $this->server->url('/echo', $targetHost);
        $response = $this->client->request($method, $this->server->url('/redirect?code=' . $code . '&to=' . rawurlencode($to), 'origin.pin.invalid'), $options);

        return $response->toArray();
    }
}
