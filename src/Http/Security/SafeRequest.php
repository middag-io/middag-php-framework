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
 * Whether a request is safe for CSRF (FW-021): its method is safe
 * (`isMethodSafe()`) and so is its real method, so a method override never
 * turns an unsafe request into a safe one (a POST with `_method=OPTIONS` is
 * checked).
 *
 * @api
 */
final class SafeRequest
{
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'QUERY'];

    public static function check(Request $request): bool
    {
        return $request->isMethodSafe() && in_array($request->getRealMethod(), self::SAFE_METHODS, true);
    }
}
