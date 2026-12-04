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

use Middag\Framework\Http\Middleware\AbstractRouteMiddleware;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route-middleware fixture: stamps `inner` on the X-Chain header in the after phase. Method-level, so it runs INSIDE {@see OuterMiddleware} (class-level).
 *
 * @internal
 */
final class InnerMiddleware extends AbstractRouteMiddleware
{
    public function before(Request $request): ?Response
    {
        return null;
    }

    public function after(Request $request, Response $response): Response
    {
        $response->headers->set('X-Chain', trim(($response->headers->get('X-Chain') ?? '') . ' inner'));

        return $response;
    }
}
