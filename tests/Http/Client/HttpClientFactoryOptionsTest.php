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
use Middag\Framework\Http\HttpClientFactory;
use Middag\Framework\Tests\Http\Client\Support\LocalServer;
use Middag\Framework\Tests\Http\Client\Support\ScriptedGuard;
use Middag\Framework\Tests\Http\Client\Support\TestCertificate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The factory options `base_uri` and `max_redirects` apply at the guard level
 * too, not only to the transport behind it. The guard's DNS is scripted through
 * the factory's private assembly method (a public name cannot be made to
 * resolve to the local server otherwise).
 *
 * @internal
 */
#[CoversClass(HttpClientFactory::class)]
#[CoversClass(GuardedHttpClient::class)]
final class HttpClientFactoryOptionsTest extends TestCase
{
    private LocalServer $server;

    private ScriptedGuard $guard;

    protected function setUp(): void
    {
        $this->server = new LocalServer();

        if (!$this->server->start()) {
            self::markTestSkipped('proc_open is unavailable.');
        }

        $this->guard = new ScriptedGuard(['api.pin.invalid' => '127.0.0.1', 'hop.pin.invalid' => '127.0.0.1']);
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    #[Test]
    public function aBaseUriFromTheOptionsResolvesARelativeUrlBeforeTheDestinationCheck(): void
    {
        $client = $this->stack(['base_uri' => $this->server->url('/api/', 'api.pin.invalid')]);

        self::assertSame(200, $client->request('GET', 'items')->getStatusCode());
        self::assertSame(['GET /api/items host=api.pin.invalid:' . $this->server->port()], $this->server->requests());
        self::assertSame(['api.pin.invalid'], $this->guard->pinned);
    }

    #[Test]
    public function aBaseUriFromTheArgumentWorksTheSameWay(): void
    {
        $client = $this->stack([], $this->server->url('/api/', 'api.pin.invalid'));

        self::assertSame(200, $client->request('GET', 'items')->getStatusCode());
        self::assertSame(['GET /api/items host=api.pin.invalid:' . $this->server->port()], $this->server->requests());
    }

    #[Test]
    public function aBaseUriToAPrivateAddressIsStillRefused(): void
    {
        $client = HttpClientFactory::create(['base_uri' => $this->server->url('/api/')]);

        try {
            $client->request('GET', 'items')->getStatusCode();
            self::fail('The private base URI must be refused.');
        } catch (TransportExceptionInterface) {
            self::assertSame([], $this->server->requests());
        }
    }

    #[Test]
    public function aBaseUriToAPrivateNameIsRefusedByTheGuardNotJustTheLiteral(): void
    {
        $client = $this->stack(['base_uri' => 'https://nowhere.pin.invalid:' . $this->server->port() . '/api/']);

        try {
            $client->request('GET', 'items')->getStatusCode();
            self::fail('The unresolvable name must be refused.');
        } catch (TransportExceptionInterface) {
            self::assertSame([], $this->server->requests());
        }
    }

    #[Test]
    public function maxRedirectsOfOneStopsAfterOneRedirect(): void
    {
        $second = $this->server->url('/redirect?to=' . rawurlencode($this->server->url('/ok', 'hop.pin.invalid')), 'hop.pin.invalid');
        $client = $this->stack(['max_redirects' => 1]);

        $response = $client->request('GET', $this->server->url('/redirect?to=' . rawurlencode($second), 'api.pin.invalid'));

        self::assertSame(302, $response->getStatusCode(), 'The second redirect must not be followed.');
        self::assertCount(2, $this->server->requests());
    }

    #[Test]
    public function maxRedirectsOfZeroReturnsTheRedirect(): void
    {
        $client = $this->stack(['max_redirects' => 0]);

        $response = $client->request('GET', $this->server->url('/redirect?to=' . rawurlencode($this->server->url('/ok', 'hop.pin.invalid')), 'api.pin.invalid'));

        self::assertSame(302, $response->getStatusCode());
        self::assertCount(1, $this->server->requests());
    }

    #[Test]
    public function withoutTheOptionRedirectsAreFollowed(): void
    {
        $client = $this->stack([]);

        $response = $client->request('GET', $this->server->url('/redirect?to=' . rawurlencode($this->server->url('/ok', 'hop.pin.invalid')), 'api.pin.invalid'));

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(2, $this->server->requests());
    }

    #[Test]
    public function theOriginsThatAWriteMayFollowToComeFromTheOptions(): void
    {
        $url = $this->server->url('/redirect?code=307&to=' . rawurlencode($this->server->url('/ok', 'hop.pin.invalid')), 'api.pin.invalid');

        try {
            $this->stack([])->request('POST', $url, ['body' => 'x'])->getStatusCode();
            self::fail('The write went to another origin.');
        } catch (TransportExceptionInterface) {
            self::assertCount(1, $this->server->requests());
        }

        $named = $this->stack(['extra' => ['redirect_origins' => ['https://hop.pin.invalid:' . $this->server->port()]]]);
        self::assertSame(200, $named->request('POST', $url, ['body' => 'x'])->getStatusCode());
    }

    #[Test]
    public function aDefaultHeaderIsSentAndDoesNotFollowARedirectToAnotherOrigin(): void
    {
        $client = $this->stack(['headers' => ['X-Api-Key' => 's3cret']]);

        $same = $client->request('GET', $this->server->url('/echo', 'api.pin.invalid'))->toArray();
        $other = $client->request('GET', $this->server->url('/redirect?to=' . rawurlencode($this->server->url('/echo', 'hop.pin.invalid')), 'api.pin.invalid'))->toArray();

        self::assertSame('s3cret', $same['headers']['x-api-key'] ?? null);
        self::assertArrayNotHasKey('x-api-key', $other['headers']);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function stack(array $options, ?string $baseUri = null): HttpClientInterface
    {
        $assemble = new ReflectionMethod(HttpClientFactory::class, 'assemble');

        $client = $assemble->invoke(null, $options + TestCertificate::trusted(), $baseUri, null, 3, $this->guard);
        self::assertInstanceOf(GuardedHttpClient::class, $client);

        return $client;
    }
}
