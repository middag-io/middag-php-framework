<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Security;

use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\DependencyInjection\CsrfServices;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Security\CsrfTokenShareListener;
use Middag\Framework\Http\Security\SessionCsrfTokenStorage;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockFileSessionStorage;

/**
 * A login rendered in place (a 200, no 303) fails closed (FW-021). The token
 * shared as the `csrfToken` prop was read before the action rotated the session,
 * so the page that action renders carries a stale prop; only the `XSRF-TOKEN`
 * cookie, which {@see CsrfTokenShareListener::refresh()} re-reads, is current.
 * A client that posts the stale prop gets 403 `csrf_token_mismatch`, never a
 * silent acceptance.
 *
 * @internal
 */
#[CoversClass(CsrfTokenShareListener::class)]
final class CsrfInPlaceLoginTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/middag-csrf-inplace-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        InertiaManager::flush();
    }

    protected function tearDown(): void
    {
        InertiaManager::flush();

        foreach (glob($this->directory . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->directory);
    }

    #[Test]
    public function thePropTokenAfterAnInPlaceLoginIsRefusedAndTheCookieTokenWorks(): void
    {
        $session = new Session(new MockFileSessionStorage($this->directory));
        $auth = new SessionAuthenticator($session, new SessionCsrfTokenStorage($session));

        $kernel = KernelHarness::create()
            ->route('page', '/page', static fn (): Response => new Response('page'), ['GET'])
            ->route('write', '/write', static fn (): Response => new Response('write'), ['POST'])
            ->route('login', '/login', static function () use ($auth): Response {
                $auth->login(7);

                // Rendered in place: the body carries the prop shared before the rotation.
                $prop = InertiaManager::getShared()[CsrfTokenShareListener::PROP] ?? '';

                return new Response(is_string($prop) ? $prop : '');
            }, ['POST'])
            ->service(SessionInterface::class, $session)
            ->configure(static function (ContainerBuilder $container): void {
                CsrfServices::register($container);
            })
            ->build();

        $send = static function (string $method, string $path, ?string $token = null) use ($kernel, $session): Response {
            $request = Request::create('https://app.example.test' . $path, $method);
            $request->setSession($session);
            // A visitor that already has a session.
            $request->cookies->set($session->getName(), 'known');
            $request->headers->set('Accept', 'application/json');

            if (null !== $token) {
                $request->headers->set('X-XSRF-TOKEN', $token);
            }

            return $kernel->handleRequest($request);
        };

        $before = $this->cookie($send('GET', '/page'));
        self::assertNotNull($before);

        $login = $send('POST', '/login', $before);
        self::assertSame(200, $login->getStatusCode(), 'rendered in place, no redirect');
        $stale = $login->getContent();
        $after = $this->cookie($login);
        self::assertIsString($stale);
        self::assertNotSame('', $stale);
        self::assertNotNull($after, 'the cookie is refreshed after the rotation');

        $refused = $send('POST', '/write', $stale);
        self::assertSame(403, $refused->getStatusCode(), 'the stale prop token fails closed');
        self::assertStringContainsString('csrf_token_mismatch', (string) $refused->getContent());

        self::assertSame(200, $send('POST', '/write', $after)->getStatusCode(), 'the cookie token works');
    }

    private function cookie(Response $response): ?string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ('XSRF-TOKEN' === $cookie->getName()) {
                return $cookie->getValue();
            }
        }

        return null;
    }
}
