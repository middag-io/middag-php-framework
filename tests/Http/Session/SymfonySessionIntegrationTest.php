<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Session;

use Middag\Framework\Http\Inertia\XsrfCookieListener;
use Middag\Framework\Http\Security\CsrfTokenShareListener;
use Middag\Framework\Http\Session\RequestSessionListener;
use Middag\Framework\Http\Session\SaveSessionListener;
use Middag\Framework\Http\Session\SessionCacheControlListener;
use Middag\Framework\Http\Session\SessionOptionsResolver;
use Middag\Framework\Http\Session\SessionStorageFactory;
use Middag\Framework\Tests\Http\Session\Support\BuiltInServer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The session over real HTTP (PHP's built-in web server): the cookie flags, the
 * cache header and the saved data are what a client sees. A unit test of the
 * options alone would not catch a flag lost on its way to `Set-Cookie`.
 *
 * The reference for the Cache-Control case is Symfony's `AbstractSessionListenerTest`.
 *
 * @internal
 */
#[CoversClass(RequestSessionListener::class)]
#[CoversClass(SaveSessionListener::class)]
#[CoversClass(SessionCacheControlListener::class)]
#[CoversClass(SessionStorageFactory::class)]
#[CoversClass(SessionOptionsResolver::class)]
#[CoversClass(CsrfTokenShareListener::class)]
#[CoversClass(XsrfCookieListener::class)]
final class SymfonySessionIntegrationTest extends TestCase
{
    private BuiltInServer $server;

    protected function setUp(): void
    {
        $this->server = new BuiltInServer();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    #[Test]
    public function theCookieIsHttpOnlyAndLaxAndNotSecureOverHttp(): void
    {
        $this->startServer();

        $cookie = BuiltInServer::sessionCookie($this->server->get('/use'));

        $this->assertStringContainsStringIgnoringCase('; HttpOnly', $cookie);
        $this->assertStringContainsStringIgnoringCase('; SameSite=Lax', $cookie);
        $this->assertStringNotContainsStringIgnoringCase('; secure', $cookie);
    }

    #[Test]
    public function theCookieIsSecureWhenTlsEndsAtPhp(): void
    {
        $this->startServer();

        $cookie = BuiltInServer::sessionCookie($this->server->get('/use?https=1'));

        $this->assertStringContainsStringIgnoringCase('; secure', $cookie);
        $this->assertStringContainsStringIgnoringCase('; HttpOnly', $cookie);
    }

    #[Test]
    public function theCookieIsSecureBehindATrustedProxy(): void
    {
        $this->startServer();

        $cookie = BuiltInServer::sessionCookie($this->server->get('/use?trust=1', ['X-Forwarded-Proto: https']));

        $this->assertStringContainsStringIgnoringCase('; secure', $cookie);
    }

    #[Test]
    public function aForwardedProtoFromAnUntrustedPeerDoesNotMakeItSecure(): void
    {
        $this->startServer();

        $cookie = BuiltInServer::sessionCookie($this->server->get('/use', ['X-Forwarded-Proto: https']));

        $this->assertStringNotContainsStringIgnoringCase('; secure', $cookie);
    }

    #[Test]
    public function aUsedSessionAnswersPrivateWithASingleCacheControlHeader(): void
    {
        $this->startServer();

        $response = $this->server->get('/use');
        $cacheControl = BuiltInServer::headerValues($response, 'Cache-Control');

        $this->assertCount(1, $cacheControl, 'PHP sends no cache header of its own; the listener owns the one');
        $this->assertStringContainsString('private', $cacheControl[0]);
        $this->assertStringContainsString('max-age=0', $cacheControl[0]);
        $this->assertStringContainsString('must-revalidate', $cacheControl[0]);
        $this->assertNotSame([], BuiltInServer::headerValues($response, 'Expires'));
    }

    #[Test]
    public function aResponseThatNeverUsedTheSessionIsLeftAlone(): void
    {
        $this->startServer();

        $response = $this->server->get('/public');

        $this->assertStringContainsString('public', BuiltInServer::headerValues($response, 'Cache-Control')[0]);
        $this->assertSame([], BuiltInServer::headerValues($response, 'Set-Cookie'));
    }

    #[Test]
    public function theSessionIsSavedAndReadBackOnTheNextRequest(): void
    {
        $this->startServer();

        $cookie = BuiltInServer::sessionCookie($this->server->get('/use'));
        $this->assertSame(1, preg_match('/PHPSESSID=([^;]+)/', $cookie, $matches));

        $second = $this->server->get('/use', ['Cookie: PHPSESSID=' . $matches[1]]);

        $this->assertSame('seen 2', $second['body']);
    }

    #[Test]
    public function theXsrfCookieIsNotSecureNorHttpOnlyOverPlainHttp(): void
    {
        $this->startServer();

        $cookie = $this->xsrfCookie($this->server->get('/xsrf'));

        $this->assertStringNotContainsStringIgnoringCase('; secure', $cookie);
        $this->assertStringNotContainsStringIgnoringCase('; HttpOnly', $cookie, 'the Inertia client reads it from script');
        $this->assertStringContainsString('; path=/', strtolower($cookie));
        $this->assertStringContainsStringIgnoringCase('; SameSite=Lax', $cookie);
    }

    #[Test]
    public function theXsrfCookieIsSecureWhenTlsEndsAtPhp(): void
    {
        $this->startServer();

        $cookie = $this->xsrfCookie($this->server->get('/xsrf?https=1'));

        $this->assertStringContainsStringIgnoringCase('; secure', $cookie);
        $this->assertStringNotContainsStringIgnoringCase('; HttpOnly', $cookie);
        $this->assertStringContainsStringIgnoringCase('; SameSite=Lax', $cookie);
    }

    #[Test]
    public function theXsrfCookieIsSecureBehindATrustedProxy(): void
    {
        $this->startServer();

        $cookie = $this->xsrfCookie($this->server->get('/xsrf?trust=1', ['X-Forwarded-Proto: https']));

        $this->assertStringContainsStringIgnoringCase('; secure', $cookie);
        $this->assertStringNotContainsStringIgnoringCase('; HttpOnly', $cookie);
    }

    #[Test]
    public function aForwardedProtoFromAnUntrustedPeerDoesNotMakeTheXsrfCookieSecure(): void
    {
        $this->startServer();

        $cookie = $this->xsrfCookie($this->server->get('/xsrf', ['X-Forwarded-Proto: https']));

        $this->assertStringNotContainsStringIgnoringCase('; secure', $cookie);
    }

    #[Test]
    public function theXsrfCookieTakesThePathAndSameSiteTheCompositionPasses(): void
    {
        $this->startServer();

        $cookie = $this->xsrfCookie($this->server->get('/xsrf?custom=1'));

        $this->assertStringContainsString('; path=/app', strtolower($cookie));
        $this->assertStringContainsStringIgnoringCase('; SameSite=Strict', $cookie);
        $this->assertStringNotContainsStringIgnoringCase('; HttpOnly', $cookie);
    }

    #[Test]
    public function theXsrfCookieIsAMaskedTokenThatChangesOnEveryResponse(): void
    {
        $this->startServer();

        $first = $this->xsrfCookie($this->server->get('/xsrf'));
        $second = $this->xsrfCookie($this->server->get('/xsrf'));

        $this->assertSame(1, preg_match('/XSRF-TOKEN=([^;]+)/', $first, $a));
        $this->assertSame(1, preg_match('/XSRF-TOKEN=([^;]+)/', $second, $b));
        $this->assertGreaterThan(40, \strlen($a[1]));
        $this->assertNotSame($a[1], $b[1]);
    }

    #[Test]
    public function aRouteThatOptedOutOfCsrfSetsNoXsrfCookie(): void
    {
        $this->startServer();

        $response = $this->server->get('/xsrf-exempt');

        $this->assertSame('exempt', $response['body']);

        foreach (BuiltInServer::headerValues($response, 'Set-Cookie') as $line) {
            $this->assertStringNotContainsString('XSRF-TOKEN', $line);
        }
    }

    #[Test]
    public function aStricterIniIsNotLoosened(): void
    {
        $this->startServer(['session.cookie_samesite=Strict']);

        $cookie = BuiltInServer::sessionCookie($this->server->get('/use'));

        $this->assertStringContainsStringIgnoringCase('; SameSite=Strict', $cookie);
    }

    #[Test]
    public function aPlantedSessionIdIsNotAdopted(): void
    {
        $this->startServer();
        $planted = str_repeat('a', 32);

        $response = $this->server->get('/use', ['Cookie: PHPSESSID=' . $planted]);

        $this->assertStringNotContainsString($planted, BuiltInServer::sessionCookie($response));
    }

    /**
     * @param array{headers: list<string>, body: string} $response
     */
    private function xsrfCookie(array $response): string
    {
        foreach ($response['headers'] as $header) {
            if (0 === stripos($header, 'Set-Cookie: XSRF-TOKEN=')) {
                return $header;
            }
        }

        self::fail('No XSRF-TOKEN cookie in: ' . implode(' | ', $response['headers']) . ' body: ' . $response['body']);
    }

    /**
     * @param list<string> $ini
     */
    private function startServer(array $ini = []): void
    {
        if (!$this->server->start($ini)) {
            $this->markTestSkipped('proc_open is not available, so no web server can be started.');
        }
    }
}
