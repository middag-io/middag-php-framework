<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Support;

use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Security\SessionCsrfTokenStorage;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The standalone session pieces for a test: a Symfony `Session` over the mock
 * array storage, the CSRF storage over it, and the authenticator over both.
 *
 * @internal
 */
final class StandaloneSession
{
    private function __construct() {}

    public static function session(): Session
    {
        return new Session(new MockArraySessionStorage());
    }

    public static function storage(SessionInterface $session): SessionCsrfTokenStorage
    {
        return new SessionCsrfTokenStorage($session);
    }

    public static function authenticator(?SessionInterface $session = null, string $loginPath = '/login'): SessionAuthenticator
    {
        $session ??= self::session();

        return new SessionAuthenticator($session, self::storage($session), $loginPath);
    }
}
