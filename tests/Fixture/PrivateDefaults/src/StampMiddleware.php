<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\PrivateDefaults\src;

use Middag\Framework\Http\Contract\RouteMiddlewareInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A route middleware that stamps the response.
 *
 * @internal
 */
final class StampMiddleware implements RouteMiddlewareInterface
{
    public function before(Request $request): ?Response
    {
        return null;
    }

    public function after(Request $request, Response $response): Response
    {
        $response->headers->set('X-Stamp', 'stamped');

        return $response;
    }
}
