<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Security\Conformance;

use LogicException;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\Security\AbstractCsrfTokenVerifier;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Http\Session\HostSessionStorage;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;

/**
 * The CSRF verifier conformance kit (FW-021, FW-024): every host that binds its
 * own {@see CsrfTokenVerifierInterface} (the Moodle sesskey, the WordPress
 * nonce) extends this class in its own test suite and supplies the verifier and
 * the way a client sends a valid token.
 *
 * It asserts what the gate relies on: a safe method is valid without a token, a
 * missing token is refused, a divergent origin is refused even with a valid
 * token, and a valid token is accepted. A verifier that holds one value per
 * session (the sesskey) declares it with {@see self::honoursTokenId()} returning
 * `false`.
 *
 * It also asserts that a token with one changed byte, an empty token, a token
 * of another session and a POST that carries a method override to a safe method
 * (`X-HTTP-Method-Override: GET`, `_method=GET`) with no token are refused. The
 * token tampered with is the one {@see CsrfTokenVerifierInterface::getToken()}
 * hands out, put on the request by {@see self::signWith()}; the other session
 * comes from the required {@see self::anotherSessionVerifier()}.
 *
 * A host whose verifier accepts stateless requests (a hook such as
 * {@see AbstractCsrfTokenVerifier::statelessRequestIsValid()}) returns one from
 * {@see self::statelessRequest()} and puts the browser's cookie session on a
 * request with {@see self::withCookieSession()}. The kit then asserts the two
 * conditions under which the hook is safe: a request that rides the cookie
 * session never opens the hook, so a cross-origin request with the victim's
 * cookies and the attacker's own valid bearer token is refused; and a
 * stateless request that also carries an ambient credential is refused
 * cross-origin. A host may tie the stateless verdict to the request instance
 * it authenticated (a clone or `duplicate()` is then never stateless): every
 * case that expects the hook to accept takes a fresh request from
 * {@see self::statelessRequest()}, and only a case that expects a refusal
 * clones one. A host that keeps the session per entry, whose stateless entry
 * never reads the session cookie, returns true from
 * {@see self::hostSessionIsPerEntry()}, and the cookie cases then prove that the
 * cookie opens no session there.
 *
 * @api
 */
abstract class CsrfTokenVerifierConformanceTestCase extends TestCase
{
    #[Test]
    final public function aSafeMethodIsValidWithoutAToken(): void
    {
        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            $this->assertTrue($this->verifier()->isRequestValid($this->request($method), Csrf::DEFAULT_ID), $method);
        }
    }

    #[Test]
    final public function theTokenTheVerifierHandsOutIsAString(): void
    {
        $this->assertNotSame('', $this->verifier()->getToken($this->request('GET'), Csrf::DEFAULT_ID));
    }

    #[Test]
    final public function aMissingTokenIsRefused(): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $this->assertFalse($this->verifier()->isRequestValid($this->request($method), Csrf::DEFAULT_ID), $method);
        }
    }

    #[Test]
    final public function aValidTokenIsAccepted(): void
    {
        $request = $this->request('POST');
        $this->sign($request, Csrf::DEFAULT_ID);

        $this->assertTrue($this->verifier()->isRequestValid($request, Csrf::DEFAULT_ID));
    }

    #[Test]
    final public function aDivergentOriginIsRefusedEvenWithAValidToken(): void
    {
        $request = $this->request('POST');
        $this->sign($request, Csrf::DEFAULT_ID);
        $request->headers->set('Origin', 'https://evil.example.test');

        $this->assertFalse($this->verifier()->isRequestValid($request, Csrf::DEFAULT_ID));

        $request = $this->request('POST');
        $this->sign($request, Csrf::DEFAULT_ID);
        $request->headers->set('Sec-Fetch-Site', 'cross-site');

        $this->assertFalse($this->verifier()->isRequestValid($request, Csrf::DEFAULT_ID));
    }

    #[Test]
    final public function theTokenIdIsHonouredOrDeclaredIgnored(): void
    {
        $request = $this->request('POST');
        $this->sign($request, 'another_id');

        $this->assertSame(
            !$this->honoursTokenId(),
            $this->verifier()->isRequestValid($request, Csrf::DEFAULT_ID),
            'a token of another id is refused when the verifier honours the id, and accepted when it declares it does not',
        );
    }

    #[Test]
    final public function aTokenWithOneChangedByteIsRefused(): void
    {
        $request = $this->request('POST');
        $token = $this->verifier()->getToken($request, Csrf::DEFAULT_ID);
        $this->assertNotSame('', $token);

        // A character that carries the value: the first one after the last dot
        // when the token has dot-separated parts (Symfony's masked token is
        // "prefix.key.value" and ignores the prefix), else one in the middle.
        // Never the trailing character, which may hold only base64 padding bits.
        $dot = strrpos($token, '.');
        $at = false !== $dot && $dot + 1 < strlen($token) - 1 ? $dot + 1 : intdiv(strlen($token), 2);
        $this->signWith($request, substr_replace($token, 'A' === $token[$at] ? 'B' : 'A', $at, 1));

        $this->assertFalse($this->verifier()->isRequestValid($request, Csrf::DEFAULT_ID));

        $request = $this->request('POST');
        $this->signWith($request, $token);

        $this->assertTrue($this->verifier()->isRequestValid($request, Csrf::DEFAULT_ID), 'the untouched token is accepted');
    }

    #[Test]
    final public function anEmptyTokenIsRefused(): void
    {
        $request = $this->request('POST');
        $this->signWith($request, '');

        $this->assertFalse($this->verifier()->isRequestValid($request, Csrf::DEFAULT_ID));
    }

    #[Test]
    final public function aTokenOfAnotherSessionIsRefused(): void
    {
        $other = $this->anotherSessionVerifier();

        $request = $this->request('POST');
        $token = $other->getToken($request, Csrf::DEFAULT_ID);
        $this->assertNotSame($token, $this->verifier()->getToken($request, Csrf::DEFAULT_ID), 'the two sessions hand out different tokens');

        $this->signWith($request, $token);

        $this->assertFalse($this->verifier()->isRequestValid($request, Csrf::DEFAULT_ID));
    }

    /**
     * Symfony 7.4 deprecates overriding to a safe method; the case still has to hold.
     */
    #[Test]
    #[IgnoreDeprecations]
    final public function aMethodOverrideToASafeMethodWithNoTokenIsRefused(): void
    {
        $request = $this->request('POST');
        $request->headers->set('X-HTTP-Method-Override', 'GET');

        $this->assertFalse($this->verifier()->isRequestValid($request, Csrf::DEFAULT_ID), 'X-HTTP-Method-Override');

        $override = Request::getHttpMethodParameterOverride();

        try {
            Request::enableHttpMethodParameterOverride();

            $request = $this->request('POST');
            $request->request->set('_method', 'GET');
            $request->query->set('_method', 'GET');

            $this->assertFalse($this->verifier()->isRequestValid($request, Csrf::DEFAULT_ID), '_method');
        } finally {
            if (!$override) {
                // Symfony has no public way to turn the override back off.
                (new ReflectionProperty(Request::class, 'httpMethodParameterOverride'))->setValue(null, false);
            }
        }
    }

    #[Test]
    final public function aVerifierWithAHookProvesItsContract(): void
    {
        if (!$this->hasStatelessHook()) {
            $this->assertNull($this->statelessRequest(), 'statelessRequest() returns a request, but the verifier has no stateless hook');

            return;
        }

        $this->assertInstanceOf(Request::class, $this->statelessRequest(), 'the verifier overrides statelessRequestIsValid(): statelessRequest() must return a request its hook accepts, so the kit proves the hook');
        $this->assertInstanceOf(Request::class, $this->statelessRequestOfAnotherUser(), 'the verifier overrides statelessRequestIsValid(): statelessRequestOfAnotherUser() must return a request with a valid credential of another user');
    }

    #[Test]
    final public function aCookieSessionKeepsTheStatelessHookClosed(): void
    {
        $request = $this->statelessRequest();

        if (!$request instanceof Request) {
            $this->assertFalse($this->verifier()->isRequestValid($this->crossOrigin($this->request('POST')), Csrf::DEFAULT_ID), 'a cross-origin POST without a token');

            return;
        }

        // A fresh request, never a clone: a host may tie the stateless verdict
        // to the request instance it authenticated.
        $this->assertTrue($this->verifier()->isRequestValid($this->statelessRequest() ?? $request, Csrf::DEFAULT_ID), 'statelessRequest() must return a request the hook accepts');

        $this->withCookieSession($request);

        if ($this->hostSessionIsPerEntry()) {
            // The stateless entry never reads the session cookie: the host
            // session stays closed, so the hook never answers for a cookie's user.
            $this->assertFalse($this->hostSessionStorageOrFail()->hostSessionActive(), 'the host session opened from the cookie on the stateless entry, which a per-entry host never does');

            return;
        }

        $this->assertFalse($this->verifier()->isRequestValid($this->crossOrigin($request), Csrf::DEFAULT_ID), 'a cross-origin request that rides the cookie session reached the hook');
    }

    #[Test]
    final public function aValidCredentialOfAnotherUserWithTheVictimsCookieIsRefused(): void
    {
        $request = $this->statelessRequestOfAnotherUser();

        if (!$request instanceof Request) {
            $this->assertFalse($this->verifier()->isRequestValid($this->request('POST'), Csrf::DEFAULT_ID), 'a POST without a token');

            return;
        }

        if ($this->hostSessionIsPerEntry()) {
            // The cookie changes nothing on the stateless entry: the verdict
            // with the victim's cookie is the verdict without it. A fresh
            // request for each measure, never a clone.
            $without = $this->verifier()->isRequestValid($request, Csrf::DEFAULT_ID);
            $withCookie = $this->statelessRequestOfAnotherUser();
            $this->assertInstanceOf(Request::class, $withCookie);
            $this->withCookieSession($withCookie);

            $this->assertSame($without, $this->verifier()->isRequestValid($withCookie, Csrf::DEFAULT_ID), "the victim's cookie changed the verdict on the stateless entry");
            $this->assertFalse($this->hostSessionStorageOrFail()->hostSessionActive(), 'the host session opened from the cookie on the stateless entry');

            return;
        }

        $this->withCookieSession($request);

        // Same origin and no CSRF token: only the hook could accept it, and
        // the request would then act as the cookie's user with another user's
        // credential.
        $this->assertFalse($this->verifier()->isRequestValid($request, Csrf::DEFAULT_ID), "the hook accepted another user's credential on a request that rides the victim's cookie session");
        $this->assertFalse($this->verifier()->isRequestValid($this->crossOrigin(clone $request), Csrf::DEFAULT_ID));
    }

    #[Test]
    final public function anAmbientCredentialKeepsAStatelessRequestOnTheOriginCheck(): void
    {
        $request = $this->statelessRequest() ?? $this->request('POST');
        $request->server->set('REMOTE_USER', 'someone');
        $request->server->set('PHP_AUTH_USER', 'someone');

        $this->assertFalse($this->verifier()->isRequestValid($this->crossOrigin($request), Csrf::DEFAULT_ID));
    }

    /**
     * The verifier under test. It must return the same instance, with the same
     * session, on every call, so a token made by one call validates in the next.
     */
    abstract protected function verifier(): CsrfTokenVerifierInterface;

    /**
     * Puts a valid token for `$tokenId` on the request the way the host's
     * client sends it (a header, a body field, the sesskey parameter).
     */
    abstract protected function sign(Request $request, string $tokenId): void;

    /**
     * Whether the verifier checks the token id. A verifier with one value per
     * session returns `false`: a token made for another id is then accepted.
     */
    protected function honoursTokenId(): bool
    {
        return true;
    }

    /**
     * Puts `$token`, any string, on the request where the verifier reads the
     * client's token. The default is the `X-CSRF-Token` header that
     * {@see AbstractCsrfTokenVerifier} reads;
     * a verifier that reads another source overrides it.
     */
    protected function signWith(Request $request, string $token): void
    {
        $request->headers->set('X-CSRF-Token', $token);
    }

    /**
     * A verifier bound to another session than {@see self::verifier()}, whose
     * tokens must not validate there. Required: a kit that could skip this
     * case would pass a verifier that accepts any session's token.
     */
    abstract protected function anotherSessionVerifier(): CsrfTokenVerifierInterface;

    /**
     * A same-origin request the verifier's stateless hook accepts without a
     * token and without a cookie session (a bearer token, a `wstoken`), or
     * null when the verifier has no such hook. Each call returns a new request.
     */
    protected function statelessRequest(): ?Request
    {
        return null;
    }

    /**
     * A same-origin request with a valid stateless credential of another user
     * than the one {@see self::withCookieSession()} signs in, or null when the
     * verifier has no stateless hook. The kit puts the victim's cookie session
     * on it and expects the refusal: a hook that answered `true` would let the
     * request act as the cookie's user. Required with a hook.
     */
    protected function statelessRequestOfAnotherUser(): ?Request
    {
        return null;
    }

    /**
     * Puts the browser's cookie session on `$request`, as a browser that holds
     * the user's session cookie sends it, so the host considers the request
     * authenticated by that cookie. Set the host's real session cookie (and
     * whatever the host reads it from, such as `$_COOKIE`) and boot the host's
     * session from it, as a request of a signed-in browser does; never set a
     * flag of the storage directly, which would prove the fixture and not the
     * host. Required when {@see self::statelessRequest()} returns a request.
     */
    protected function withCookieSession(Request $request): void
    {
        throw new LogicException(static::class . ' returns a stateless request and must override withCookieSession().');
    }

    /**
     * A same-origin request with the given method and no token.
     */
    protected function request(string $method): Request
    {
        return Request::create('https://app.example.test/resource', $method);
    }

    /**
     * Whether the host keeps the session per entry: its stateless entry (the
     * Moodle web-service entry, `NO_MOODLE_COOKIES`, say) never reads the
     * session cookie, so on that entry the host session is closed by
     * construction and a cookie cannot open it. Then the two cookie cases
     * prove that the cookie opens no session on the stateless entry and
     * leaves the verdict for another user's credential unchanged, instead of
     * expecting the refusal of a request that rides the session. The security
     * guarantee is the same: a request the hook accepts never acts as the
     * cookie's user. Return true only for such a host, and let the host's
     * real storage prove it, never a flag of the fixture.
     */
    protected function hostSessionIsPerEntry(): bool
    {
        return false;
    }

    /**
     * The host session storage the verifier decides with, read in the
     * per-entry mode. The default reads the one given to
     * {@see AbstractCsrfTokenVerifier::useHostSession()}; a verifier that is not
     * built on it overrides this.
     */
    protected function hostSessionStorage(): ?HostSessionStorage
    {
        $verifier = $this->verifier();

        if (!$verifier instanceof AbstractCsrfTokenVerifier) {
            return null;
        }

        $storage = (new ReflectionProperty(AbstractCsrfTokenVerifier::class, 'hostSession'))->getValue($verifier);

        return $storage instanceof HostSessionStorage ? $storage : null;
    }

    private function hostSessionStorageOrFail(): HostSessionStorage
    {
        $storage = $this->hostSessionStorage();
        $this->assertInstanceOf(HostSessionStorage::class, $storage, 'hostSessionIsPerEntry() is true, but the kit cannot read the host session storage: override hostSessionStorage()');

        return $storage;
    }

    /**
     * Whether the verifier overrides the stateless hook of
     * {@see AbstractCsrfTokenVerifier}.
     */
    private function hasStatelessHook(): bool
    {
        $verifier = $this->verifier();

        if (!$verifier instanceof AbstractCsrfTokenVerifier) {
            return false;
        }

        return AbstractCsrfTokenVerifier::class !== (new ReflectionMethod($verifier, 'statelessRequestIsValid'))->getDeclaringClass()->getName();
    }

    /**
     * `$request` as a cross-origin request: a foreign `Origin` and
     * `Sec-Fetch-Site: cross-site`.
     */
    private function crossOrigin(Request $request): Request
    {
        $request->headers->set('Origin', 'https://evil.example.test');
        $request->headers->set('Sec-Fetch-Site', 'cross-site');

        return $request;
    }
}
