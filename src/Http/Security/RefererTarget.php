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

use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Where a "go back" redirect may point: the path and query of the `Referer`,
 * only when it is absolute and has the scheme, host and port of the current
 * request (host and port as `Request` reports them, so trusted hosts apply),
 * and only when that path passes {@see TargetPath::isLocalPath()}. Anything
 * else gives the fallback. The redirect never uses the host of the `Referer`.
 *
 * Both `AbstractController::redirectBack()` and the redirect that follows a
 * failed validation call this class, so there is one rule.
 *
 * @internal
 */
final class RefererTarget
{
    private function __construct() {}

    public static function resolve(Request $request, string $fallback = '/'): string
    {
        $referer = $request->headers->get('referer');

        if (!is_string($referer) || '' === $referer || str_contains($referer, '\\') || 1 === preg_match('/[\x00-\x1F\x7F]/', $referer)) {
            return $fallback;
        }

        $parts = parse_url($referer);

        if (false === $parts || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return $fallback;
        }

        try {
            $sameOrigin = strtolower($parts['scheme']) === $request->getScheme()
                && strtolower($parts['host']) === strtolower($request->getHost())
                && ($parts['port'] ?? ('https' === strtolower($parts['scheme']) ? 443 : 80)) === (int) $request->getPort();
        } catch (SuspiciousOperationException) {
            return $fallback;
        }

        if (!$sameOrigin) {
            return $fallback;
        }

        $path = ($parts['path'] ?? '') ?: '/';

        if (isset($parts['query'])) {
            $path .= '?' . $parts['query'];
        }

        return TargetPath::isLocalPath($path) ? $path : $fallback;
    }
}
