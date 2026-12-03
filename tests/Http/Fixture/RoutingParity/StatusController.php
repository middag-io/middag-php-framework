<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture\RoutingParity;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * An invokable controller routed by its class-level #[Route] alone.
 *
 * @internal
 */
#[Route('/status', name: 'status', methods: ['GET'])]
final class StatusController
{
    public function __invoke(): JsonResponse
    {
        return new JsonResponse(['action' => 'status']);
    }
}
