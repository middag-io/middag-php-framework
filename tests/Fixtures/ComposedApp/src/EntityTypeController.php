<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\ComposedApp\src;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Persistence\Contract\EntityTypeInterface;
use Middag\Framework\Persistence\Contract\EntityTypeRegistryInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Lists the entity types of the registry.
 *
 * @internal
 */
final class EntityTypeController
{
    #[Route('/entity-types', name: 'entity_types', methods: ['GET'])]
    #[Auth(login: false)]
    public function list(EntityTypeRegistryInterface $registry): JsonResponse
    {
        return new JsonResponse(array_map(
            static fn (EntityTypeInterface $type): array => [$type->getEntityClass(), $type->getLabel()],
            $registry->all(),
        ));
    }
}
