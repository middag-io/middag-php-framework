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
 * Class-level requirements, defaults, options, methods and schemes that
 * share a key with the method route (the method's value wins) and keys of
 * their own (kept).
 *
 * @internal
 */
#[Route(
    '/shop',
    name: 'shop.',
    requirements: ['id' => '\d+', 'slug' => '[a-z]+'],
    defaults: ['format' => 'json', 'page' => 1],
    options: ['group' => 'shop', 'weight' => 1],
    methods: ['GET'],
    schemes: ['https'],
)]
final class MergingGroupController
{
    #[Route(
        '/items/{id}/{slug}',
        name: 'item',
        requirements: ['id' => '[0-9a-f]+'],
        defaults: ['format' => 'xml'],
        options: ['weight' => 2],
        methods: ['POST'],
        schemes: ['http'],
    )]
    public function item(string $id, string $slug): JsonResponse
    {
        return new JsonResponse(['id' => $id, 'slug' => $slug]);
    }

    #[Route('/list')]
    public function list(): JsonResponse
    {
        return new JsonResponse([]);
    }
}
