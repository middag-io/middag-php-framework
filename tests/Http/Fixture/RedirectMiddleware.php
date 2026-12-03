<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture;

use Middag\Framework\Http\Contract\RouteMiddlewareInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Route-middleware fixture that refuses with a 302 to a login page without
 * calling `$next`, as a login gate does.
 *
 * @internal
 */
final class RedirectMiddleware implements RouteMiddlewareInterface
{
    public function process(Request $request, callable $next): RedirectResponse
    {
        return new RedirectResponse('/login');
    }
}
