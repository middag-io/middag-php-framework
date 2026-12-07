<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Fixture;

use Middag\Framework\Http\Security\AbstractCsrfTokenVerifier;
use Middag\Framework\Tests\Http\Session\Fixture\ArrayHostSessionStorage;
use Symfony\Component\HttpFoundation\Request;

/**
 * A host verifier with a stateless hook, as a REST endpoint has: a request
 * with the bearer token `good-bearer` is accepted without a CSRF token. The
 * host's session storage says a cookie session is open once the browser's
 * session cookie is on a request ({@see self::rideCookieSession()}). Each
 * instance is one session, with its own CSRF token.
 *
 * @internal
 */
final class BearerHookCsrfVerifier extends AbstractCsrfTokenVerifier
{
    public const string SESSION_COOKIE = 'host_session';

    public readonly ArrayHostSessionStorage $storage;

    private readonly string $token;

    public function __construct()
    {
        $this->token = bin2hex(random_bytes(16));
        $this->storage = new ArrayHostSessionStorage();
        $this->storage->active = false;
        $this->useHostSession($this->storage);
    }

    /**
     * The browser sends the session cookie, and the host sees its session open.
     */
    public function rideCookieSession(Request $request): void
    {
        $request->cookies->set(self::SESSION_COOKIE, 'victim');
        $this->storage->active = true;
    }

    public function getToken(Request $request, string $tokenId): string
    {
        return hash_hmac('sha256', $tokenId, $this->token);
    }

    protected function statelessRequestIsValid(Request $request, string $tokenId): ?bool
    {
        return 'Bearer good-bearer' === $request->headers->get('Authorization') ? true : null;
    }

    protected function isTokenValid(Request $request, string $tokenId, string $value): bool
    {
        return hash_equals($this->getToken($request, $tokenId), $value);
    }
}
