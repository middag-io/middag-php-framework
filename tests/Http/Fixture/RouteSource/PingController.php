<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture\RouteSource;

use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * A controller with no `#[Route]` of its own: its route exists only because a
 * route source put it in the collection while the router was being built.
 *
 * @internal
 */
final class PingController
{
    public function ping(string $name): JsonResponse
    {
        return new JsonResponse(['action' => 'ping', 'name' => $name]);
    }
}
