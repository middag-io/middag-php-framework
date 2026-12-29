<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * The page a visitor asked for before login, kept in the session so the login
 * controller can send the user back to it (FW-020, Login redirect and target
 * path).
 *
 * The value is a local path and query, never a host: {@see self::isLocalPath()}
 * is the one rule for what counts as local, and `redirectBack()` and the
 * validation redirect apply it to the `Referer` too.
 *
 * ```php
 * return new RedirectResponse(TargetPath::pull($request->getSession()), 303);
 * ```
 *
 * @api
 */
final class TargetPath
{
    /** The session key that holds the target path. */
    public const string KEY = '_middag.target_path';

    /** The longest path and query that is kept, in bytes. */
    public const int MAX_LENGTH = 2048;

    private function __construct() {}

    /**
     * Remembers the requested page, for a safe method that is not an XML HTTP
     * request. An Inertia visit is saved: its URL is the page URL.
     */
    public static function save(SessionInterface $session, Request $request): void
    {
        $target = self::targetOf($request);

        if (null !== $target) {
            $session->set(self::KEY, $target);
        }
    }

    /**
     * The page {@see self::save()} would remember for `$request`: its local
     * path and query, for a safe method that is not an XML HTTP request (an
     * Inertia visit counts); null when nothing would be saved. Never a host.
     */
    public static function targetOf(Request $request): ?string
    {
        if (!$request->isMethodSafe() || $request->isXmlHttpRequest() && !$request->headers->has('X-Inertia')) {
            return null;
        }

        $target = $request->getRequestUri();

        return self::isLocalPath($target) ? $target : null;
    }

    /**
     * The saved path, left in the session; null when none or when it is not local.
     */
    public static function peek(SessionInterface $session): ?string
    {
        $value = $session->get(self::KEY);

        return is_string($value) && self::isLocalPath($value) ? $value : null;
    }

    /**
     * The saved path, removed from the session. Anything that is not a local
     * path gives `$default`.
     */
    public static function pull(SessionInterface $session, string $default = '/'): string
    {
        $value = $session->remove(self::KEY);

        return is_string($value) && self::isLocalPath($value) ? $value : $default;
    }

    /**
     * Whether `$path` is a path on this host: one leading `/`, not `//`, no
     * backslash, no control character (raw or percent-encoded), no scheme, no
     * segment `.` or `..`, and at most {@see self::MAX_LENGTH} bytes. A browser
     * takes `.` and `..` away before it asks, so a page never has them; what is
     * left of `/a/..//name` would begin with `//`, which names a host.
     */
    public static function isLocalPath(string $path): bool
    {
        if ('' === $path || '/' !== $path[0] || str_contains($path, '\\') || self::MAX_LENGTH < strlen($path)) {
            return false;
        }

        // Decoded until nothing changes, because the servers in front may decode it,
        // each once, before they read the segments.
        for ($segments = substr($path, 0, strcspn($path, '?#')), $all = $path, $before = null; $before !== $all;) {
            $before = $all;
            $segments = rawurldecode($segments);
            $all = rawurldecode($all);
        }

        // A backslash separates as a slash does, and `;`, `?` and `#` end a segment.
        return 1 !== preg_match('#^[/\\\]{2}|[/\\\]\.{1,2}(?:[/\\\;?\#]|$)#D', $segments)
            && 1 !== preg_match('/[\x00-\x1F\x7F]/', $path . $all);
    }
}
