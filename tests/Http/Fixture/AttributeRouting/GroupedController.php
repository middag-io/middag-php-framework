<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture\AttributeRouting;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Class-level #[Route] carrying every argument a group shares.
 *
 * @internal
 */
#[Route('/api', name: 'api.', requirements: ['id' => '\d+'], defaults: ['format' => 'json'], methods: ['GET'])]
final class GroupedController
{
    #[Route('', name: 'index')]
    public function index(): JsonResponse
    {
        return new JsonResponse(['action' => 'index']);
    }

    #[Route('/items/{id}', name: 'item', defaults: ['format' => 'xml'], methods: ['HEAD'])]
    public function item(string $id): JsonResponse
    {
        return new JsonResponse(['action' => 'item', 'id' => $id]);
    }
}
