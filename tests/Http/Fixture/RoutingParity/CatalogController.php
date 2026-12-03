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
 * A resource controller under a class-level prefix: an empty-path index,
 * per-method routes on one path, an alias, unnamed routes, an optional
 * placeholder and a catch-all that a higher-priority route overtakes.
 *
 * Method order matters: `page` is declared before `latest`, so only the
 * priority lets `/catalog/latest` reach `latest`.
 *
 * @internal
 */
#[Route('/catalog', name: 'catalog.')]
final class CatalogController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): JsonResponse
    {
        return new JsonResponse(['action' => 'index']);
    }

    #[Route('/items', name: 'items.create', methods: ['POST'])]
    public function create(): JsonResponse
    {
        return new JsonResponse(['action' => 'create']);
    }

    #[Route('/items/{id}', name: 'items.show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(string $id): JsonResponse
    {
        return new JsonResponse(['action' => 'show', 'id' => $id]);
    }

    #[Route('/items/{id}', name: 'items.update', requirements: ['id' => '\d+'], methods: ['PUT', 'PATCH'])]
    public function update(string $id): JsonResponse
    {
        return new JsonResponse(['action' => 'update', 'id' => $id]);
    }

    #[Route('/items/{id}', name: 'items.delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        return new JsonResponse(['action' => 'delete', 'id' => $id]);
    }

    #[Route('/search', name: 'search', methods: ['GET'], alias: ['catalog.find'])]
    public function search(): JsonResponse
    {
        return new JsonResponse(['action' => 'search']);
    }

    #[Route('/export', methods: ['GET'])]
    #[Route('/export.csv', methods: ['GET'])]
    public function export(): JsonResponse
    {
        return new JsonResponse(['action' => 'export']);
    }

    #[Route('/browse/{page}', name: 'browse', requirements: ['page' => '\d+'], methods: ['GET'])]
    public function browse(int $page = 1): JsonResponse
    {
        return new JsonResponse(['action' => 'browse', 'page' => $page]);
    }

    #[Route('/{slug}', name: 'page', methods: ['GET'])]
    public function page(string $slug): JsonResponse
    {
        return new JsonResponse(['action' => 'page', 'slug' => $slug]);
    }

    #[Route('/latest', name: 'latest', methods: ['GET'], priority: 1)]
    public function latest(): JsonResponse
    {
        return new JsonResponse(['action' => 'latest']);
    }
}
