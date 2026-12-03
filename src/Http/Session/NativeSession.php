<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Session;

use Middag\Framework\Http\Contract\SessionInterface;

/**
 * Native PHP session store over {@see $_SESSION}.
 *
 * The standalone default. {@see self::start()} opens the session lazily and is
 * safe to call repeatedly (and on the CLI SAPI, where it is a no-op so workers
 * and tests never trip a "headers already sent" warning). Wire it behind
 * {@see SessionInterface} and start it once via {@see StartSessionMiddleware}.
 *
 * The session opens with the defaults a Symfony application gets:
 * `use_strict_mode` and `use_only_cookies` on, an `HttpOnly` cookie with
 * `SameSite=Lax`, and the `Secure` flag when the request is HTTPS (the `HTTPS`
 * server variable; behind a TLS-terminating proxy set `session.cookie_secure`
 * yourself). Options are only ever tightened: a flag that is off is turned
 * on and an empty SameSite becomes `Lax`, while a value the host set through
 * php.ini or `ini_set()` (a `Strict` or `None` SameSite, a secure cookie) is
 * kept. A session the host already started is left untouched, which is also
 * the way to open it with other options.
 *
 * @api
 */
final class NativeSession implements SessionInterface
{
    public function start(): void
    {
        if (\PHP_SAPI === 'cli') {
            return;
        }

        // PHPUnit always runs under the cli SAPI, so the web-only session
        // path below is unreachable in any test run (R-05).
        // @codeCoverageIgnoreStart
        if (session_status() === \PHP_SESSION_NONE) {
            session_start(NativeSessionOptions::resolve(NativeSessionOptions::currentIni(), $_SERVER));
        }
        // @codeCoverageIgnoreEnd
    }

    public function has(string $key): bool
    {
        return isset($_SESSION[$key]);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public function remove(string $key): void
    {
        unset($_SESSION[$key]);
    }

    public function clear(): void
    {
        $_SESSION = [];
    }

    public function regenerate(bool $deleteOld = true): void
    {
        if (\PHP_SAPI === 'cli') {
            return;
        }

        // PHPUnit always runs under the cli SAPI (R-05).
        // @codeCoverageIgnoreStart
        if (session_status() === \PHP_SESSION_ACTIVE) {
            session_regenerate_id($deleteOld);
        }
        // @codeCoverageIgnoreEnd
    }
}
