<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Auth;

use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Security\CsrfTokenVerifierFactory;
use Middag\Framework\Http\Security\SessionCsrfTokenStorage;
use Middag\Framework\Http\Security\SymfonyCsrfTokenVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockFileSessionStorage;

/**
 * Login and logout rotate the session and the CSRF token (FW-021): login
 * migrates the session and clears the tokens, logout invalidates the session
 * and clears them, and a session cookie from before the logout neither
 * authenticates nor validates an old token.
 *
 * The session lives in a file store, so a later "request" that presents the old
 * session id reads what the store still holds, as a browser with the old cookie.
 *
 * @internal
 */
#[CoversClass(SessionAuthenticator::class)]
final class SessionAuthenticatorCsrfRotationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/middag-csrf-rotation-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->directory);
    }

    #[Test]
    public function loginMigratesTheSessionAndClearsTheTokens(): void
    {
        [$session, $storage, $verifier, $auth] = $this->standalone();
        $request = $this->request($session);

        $anonymousToken = $verifier->getToken($request, 'middag');
        $session->save();
        $before = $session->getId();
        self::assertNotSame('', $before);

        $auth->login(7);

        self::assertNotSame($before, $session->getId(), 'the session id changes at login');
        self::assertFalse($storage->hasToken('https-middag'), 'the stored token is gone');
        self::assertSame(7, $auth->id());

        $request->headers->set('X-CSRF-Token', $anonymousToken);
        self::assertFalse($verifier->isRequestValid($request, 'middag'), 'a token read before the login stops validating');

        $request->headers->set('X-CSRF-Token', $verifier->getToken($request, 'middag'));
        self::assertTrue($verifier->isRequestValid($request, 'middag'), 'a new token works');
    }

    #[Test]
    public function logoutInvalidatesTheSessionAndClearsTheTokens(): void
    {
        [$session, $storage, $verifier, $auth] = $this->standalone();
        $request = $this->request($session);
        $auth->login(7);
        $token = $verifier->getToken($request, 'middag');
        $session->set('cart', ['a']);
        $before = $session->getId();

        $auth->logout();

        self::assertNotSame($before, $session->getId());
        self::assertFalse($auth->check());
        self::assertNull($session->get('cart'));
        self::assertFalse($storage->hasToken('https-middag'));

        $request->headers->set('X-CSRF-Token', $token);
        self::assertFalse($verifier->isRequestValid($request, 'middag'));
    }

    #[Test]
    public function anOldSessionCookieDoesNotAuthenticateAfterLogout(): void
    {
        [$session, , $verifier, $auth] = $this->standalone();
        $request = $this->request($session);

        $auth->login(7);
        $oldToken = $verifier->getToken($request, 'middag');
        $session->save();
        $oldId = $session->getId();

        // A second client holds the cookie of the old session: before the
        // logout that id authenticates, so the check below is meaningful.
        self::assertTrue($this->standalone($oldId)[3]->check());

        $auth->logout();
        $session->save();

        [$stale, , $staleVerifier, $staleAuth] = $this->standalone($oldId);
        $staleRequest = $this->request($stale);
        $staleRequest->headers->set('X-CSRF-Token', $oldToken);

        self::assertFalse($staleAuth->check(), 'the old session cookie does not authenticate after the logout');
        self::assertNull($staleAuth->id());
        self::assertFalse($staleVerifier->isRequestValid($staleRequest, 'middag'), 'the old CSRF token stops validating');
    }

    /**
     * A session over the file store (optionally at an existing id), the CSRF
     * storage and verifier over it, and the authenticator over both.
     *
     * @return array{0: Session, 1: SessionCsrfTokenStorage, 2: SymfonyCsrfTokenVerifier, 3: SessionAuthenticator}
     */
    private function standalone(?string $sessionId = null): array
    {
        $storage = new MockFileSessionStorage($this->directory);

        if (null !== $sessionId) {
            $storage->setId($sessionId);
        }

        $session = new Session($storage);
        $tokens = new SessionCsrfTokenStorage($session);

        return [$session, $tokens, new SymfonyCsrfTokenVerifier(new CsrfTokenVerifierFactory($tokens)), new SessionAuthenticator($session, $tokens)];
    }

    private function request(Session $session): Request
    {
        $request = Request::create('https://app.example.test/resource', 'POST');
        $request->setSession($session);

        return $request;
    }
}
