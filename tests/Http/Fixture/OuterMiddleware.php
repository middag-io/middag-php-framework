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
 * Route-middleware fixture: stamps `outer` on the X-Chain header after the chain
 * resolves, proving post-processing and (with {@see InnerMiddleware}) ordering.
 *
 * @internal
 */
final class OuterMiddleware extends AbstractRouteMiddleware
{
    public function before(Request $request): ?Response
    {
        return null;
    }

    public function after(Request $request, Response $response): Response
    {
        $response->headers->set('X-Chain', trim(($response->headers->get('X-Chain') ?? '') . ' outer'));

        return $response;
    }
}
