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

/**
 * Computes the safe `session_start()` options {@see NativeSession} opens with.
 *
 * Mirrors the defaults a Symfony application gets: `use_strict_mode` on (the
 * NativeSessionStorage default), plus the FrameworkBundle cookie defaults
 * `cookie_httponly`, `cookie_samesite=Lax` and `cookie_secure` when the request
 * is HTTPS. Options are only ever tightened: a flag that is off is turned on
 * and an empty SameSite becomes `Lax`; a value the host already configured
 * through php.ini or `ini_set()` (a `Strict` or `None` SameSite, a secure
 * cookie) is kept.
 *
 * @internal
 */
final class NativeSessionOptions
{
    /**
     * @param array<string, false|string> $ini    current `session.*` ini values, keyed without the `session.` prefix
     * @param array<string, mixed>        $server the `$_SERVER` superglobal (or a stub in tests)
     *
     * @return array<string, int|string> options for `session_start()`
     */
    public static function resolve(array $ini, array $server): array
    {
        $options = [];

        foreach (['use_strict_mode', 'use_only_cookies', 'cookie_httponly'] as $flag) {
            if (!self::enabled($ini[$flag] ?? false)) {
                $options[$flag] = 1;
            }
        }

        $sameSite = $ini['cookie_samesite'] ?? false;

        if ($sameSite === false || $sameSite === '') {
            $options['cookie_samesite'] = 'Lax';
        }

        if (!self::enabled($ini['cookie_secure'] ?? false) && self::isHttps($server)) {
            $options['cookie_secure'] = 1;
        }

        return $options;
    }

    /**
     * Read the current values of the directives {@see self::resolve()} looks at.
     *
     * @return array<string, false|string>
     */
    public static function currentIni(): array
    {
        $ini = [];

        foreach (['use_strict_mode', 'use_only_cookies', 'cookie_httponly', 'cookie_samesite', 'cookie_secure'] as $key) {
            $ini[$key] = \ini_get('session.' . $key);
        }

        return $ini;
    }

    /**
     * Same test as Symfony's Request::isSecure() without trusted proxies:
     * the `HTTPS` server variable set to anything but empty or "off".
     *
     * @param array<string, mixed> $server
     */
    private static function isHttps(array $server): bool
    {
        $https = $server['HTTPS'] ?? '';

        return is_string($https) && $https !== '' && strtolower($https) !== 'off';
    }

    private static function enabled(false|string $value): bool
    {
        return $value !== false && filter_var($value, \FILTER_VALIDATE_BOOL);
    }
}
