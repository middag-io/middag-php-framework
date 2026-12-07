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
use Middag\Framework\Http\Session\HostSessionStorage;
use Symfony\Component\HttpFoundation\Request;
use WeakMap;

/**
 * A host verifier with a stateless hook, as a REST endpoint has: a request
 * with a bearer token of a known user is accepted without a CSRF token. The
 * host's session storage reads the browser's session cookie, as a host does,
 * so a request that carries it rides the cookie session and the hook never
 * sees it. Each instance is one session, with its own CSRF token.
 *
 * @internal
 */
final class BearerHookCsrfVerifier extends AbstractCsrfTokenVerifier
{
    public const string SESSION_COOKIE = 'host_session';

    /** bearer token => user id */
    public const array TOKENS = ['good-bearer' => 'alice', 'mallory-bearer' => 'mallory'];

    public readonly HostSessionStorage $storage;

    /** @var WeakMap<Request, true> the requests the host authenticated, as a host adopts the physical request */
    private WeakMap $adopted;

    private readonly string $token;

    /**
     * @param null|HostSessionStorage $storage the host's storage; a cookie-reading one by default
     */
    public function __construct(?HostSessionStorage $storage = null)
    {
        $this->token = bin2hex(random_bytes(16));
        $this->adopted = new WeakMap();
        $this->storage = $storage ?? new CookieHostSessionStorage(self::SESSION_COOKIE);
        $this->useHostSession($this->storage);
    }

    /**
     * The browser sends the session cookie of `$userId`: on the request and,
     * as PHP fills it from the same header, in `$_COOKIE`, which the host's
     * storage reads.
     */
    public static function sendSessionCookie(Request $request, string $userId): void
    {
        $request->cookies->set(self::SESSION_COOKIE, $userId);
        $_COOKIE[self::SESSION_COOKIE] = $userId;
    }

    /**
     * The host authenticates this very request by its bearer token; a clone
     * or a duplicate of it is never stateless, as on a host that keys the
     * verdict by the request object.
     */
    public function adopt(Request $request): Request
    {
        $this->adopted[$request] = true;

        return $request;
    }

    public function getToken(Request $request, string $tokenId): string
    {
        return hash_hmac('sha256', $tokenId, $this->token);
    }

    protected function statelessRequestIsValid(Request $request, string $tokenId): ?bool
    {
        $header = (string) $request->headers->get('Authorization');

        if (!isset($this->adopted[$request]) || 1 !== preg_match('/^Bearer (\S+)$/', $header, $match) || !isset(self::TOKENS[$match[1]])) {
            return null;
        }

        // True only when the bearer is what authenticates the request: the
        // hook is never asked while a cookie session is open (the storage reads
        // the cookie), so the token's user is the request's user.
        return true;
    }

    protected function isTokenValid(Request $request, string $tokenId, string $value): bool
    {
        return hash_equals($this->getToken($request, $tokenId), $value);
    }
}
