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

use Middag\Framework\Http\Session\RequestAwareNativeSessionStorage;
use Middag\Framework\Http\Session\SessionStorageFactory;
use Middag\Framework\Tests\Http\Session\Support\BuiltInServer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The session cookie `Secure` flag follows the main request when the session
 * starts, even when the `Session` was resolved before `handle()`.
 *
 * @internal
 */
#[CoversClass(RequestAwareNativeSessionStorage::class)]
#[CoversClass(SessionStorageFactory::class)]
final class SessionCookieSecureResolutionTest extends TestCase
{
    private BuiltInServer $server;

    protected function setUp(): void
    {
        $this->server = new BuiltInServer();

        if (!$this->server->start([], __DIR__ . '/Support/early_session_router.php')) {
            $this->markTestSkipped('proc_open is not available, so no web server can be started.');
        }
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    #[Test]
    public function anHttpsRequestGetsASecureCookieEvenWhenTheSessionWasResolvedFirst(): void
    {
        $cookie = BuiltInServer::sessionCookie($this->server->get('/?https=1'));

        $this->assertMatchesRegularExpression('/;\s*secure/i', $cookie);
    }

    #[Test]
    public function anHttpRequestGetsNoSecureFlag(): void
    {
        $cookie = BuiltInServer::sessionCookie($this->server->get('/'));

        $this->assertDoesNotMatchRegularExpression('/;\s*secure/i', $cookie);
    }

    #[Test]
    public function aTrustedProxyForwardingHttpsGetsASecureCookie(): void
    {
        $cookie = BuiltInServer::sessionCookie($this->server->get('/?trust=1', ['X-Forwarded-Proto: https']));

        $this->assertMatchesRegularExpression('/;\s*secure/i', $cookie);
    }

    #[Test]
    public function anUntrustedForwardedProtoIsIgnored(): void
    {
        $cookie = BuiltInServer::sessionCookie($this->server->get('/', ['X-Forwarded-Proto: https']));

        $this->assertDoesNotMatchRegularExpression('/;\s*secure/i', $cookie);
    }

    #[Test]
    public function aNativeLoginMigratesTheFreshSessionAndWritesTheIdentity(): void
    {
        $response = $this->server->get('/login');

        $this->assertStringContainsString('done identity', $response['body']);
    }

    #[Test]
    public function aNativeLoginAfterOutputAbortsInsteadOfWritingTheIdentity(): void
    {
        $response = $this->server->get('/login-after-output');

        $this->assertStringContainsString('regeneration failed anonymous', $response['body']);
    }

    #[Test]
    public function aNativeLogoutAfterOutputAbortsInsteadOfReportingSuccess(): void
    {
        $response = $this->server->get('/logout-after-output');

        $this->assertStringContainsString('regeneration failed', $response['body']);
    }
}
