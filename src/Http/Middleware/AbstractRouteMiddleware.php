<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Middleware;

use Middag\Framework\Http\Contract\TwoPhaseRouteMiddlewareInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Base class of a route middleware: both phases are no-ops, so a middleware
 * overrides only the phase it needs.
 *
 * @api
 */
abstract class AbstractRouteMiddleware implements TwoPhaseRouteMiddlewareInterface
{
    public function before(Request $request): ?Response
    {
        return null;
    }

    public function after(Request $request, Response $response): Response
    {
        return $response;
    }
}
