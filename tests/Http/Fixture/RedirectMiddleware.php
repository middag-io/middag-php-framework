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
use Symfony\Component\HttpFoundation\Response;

/**
 * Route-middleware fixture that refuses with a 302 to a login page from `before()`, as a login gate does.
 *
 * @internal
 */
final class RedirectMiddleware implements RouteMiddlewareInterface
{
    public function before(Request $request): RedirectResponse
    {
        return new RedirectResponse('/login');
    }

    public function after(Request $request, Response $response): Response
    {
        return $response;
    }
}
