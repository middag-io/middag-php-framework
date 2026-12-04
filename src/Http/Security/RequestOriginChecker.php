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

/**
 * The same-origin check that joins the CSRF token (FW-021). It follows the
 * private origin check of Symfony's `SameOriginCsrfTokenManager`, and is
 * stricter in two places: `Origin: null` is a mismatch, and an `Origin` that is
 * present decides alone (a matching `Referer` does not rescue it).
 *
 * - `Sec-Fetch-Site` present: `true` only for `same-origin`; `same-site`,
 *   `cross-site` and `none` are `false`.
 * - Otherwise the target is `getSchemeAndHttpHost() . '/'`, and `Origin`, then
 *   `Referer`, is compared with it. A match is `true`, a header that is present
 *   and does not match is `false`.
 * - No header at all is `null`.
 *
 * The caller rejects on `false`. On `true` or `null` it still requires a valid
 * token: the origin alone never replaces the token.
 * `getSchemeAndHttpHost()` depends on the trusted proxies and trusted hosts the
 * composition sets.
 *
 * @api
 */
final class RequestOriginChecker
{
    private function __construct() {}

    public static function check(Request $request): ?bool
    {
        $fetchSite = $request->headers->get('Sec-Fetch-Site');

        if (null !== $fetchSite) {
            return 'same-origin' === $fetchSite;
        }

        $target = strtolower($request->getSchemeAndHttpHost() . '/');

        foreach (['Origin', 'Referer'] as $header) {
            if (!$request->headers->has($header)) {
                continue;
            }

            return str_starts_with(strtolower($request->headers->get($header) . '/'), $target);
        }

        return null;
    }
}
