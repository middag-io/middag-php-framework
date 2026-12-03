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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * One action per #[Route] argument, read through the attribute loader.
 *
 * @internal
 */
final class RouteArgumentsController
{
    #[Route('/items/{id}', name: 'items.show', requirements: ['id' => '\d+'], options: ['custom' => 'yes'], defaults: ['tab' => 'info'], methods: ['GET'])]
    public function show(Request $request, string $id): JsonResponse
    {
        return new JsonResponse(['action' => 'show', 'id' => $id, 'tab' => $request->attributes->get('tab')]);
    }

    #[Route('/items', name: 'items.create', methods: ['POST'])]
    public function create(): JsonResponse
    {
        return new JsonResponse(['action' => 'create']);
    }

    #[Route('/hosted', name: 'hosted', host: 'api.example.test')]
    public function hosted(): JsonResponse
    {
        return new JsonResponse(['action' => 'hosted']);
    }

    #[Route('/secure', name: 'secure', schemes: ['https'])]
    public function secure(): JsonResponse
    {
        return new JsonResponse(['action' => 'secure']);
    }

    #[Route('/café', name: 'cafe', utf8: true)]
    public function cafe(): JsonResponse
    {
        return new JsonResponse(['action' => 'cafe']);
    }

    #[Route('/pages/{page}', name: 'pages')]
    public function pages(int $page = 1): JsonResponse
    {
        return new JsonResponse(['action' => 'pages', 'page' => $page]);
    }

    #[Route('/first')]
    #[Route('/second')]
    public function repeated(): JsonResponse
    {
        return new JsonResponse(['action' => 'repeated']);
    }

    #[Route('/blog/{slug}', name: 'blog.show')]
    public function blogShow(string $slug): JsonResponse
    {
        return new JsonResponse(['action' => 'blog.show', 'slug' => $slug]);
    }

    #[Route('/blog/latest', name: 'blog.latest', priority: 10)]
    public function blogLatest(): JsonResponse
    {
        return new JsonResponse(['action' => 'blog.latest']);
    }

    #[Route('/aliased', name: 'aliased', alias: ['aliased.legacy'])]
    public function aliased(): JsonResponse
    {
        return new JsonResponse(['action' => 'aliased']);
    }

    #[Route(['en' => '/about', 'fr' => '/a-propos'], name: 'about')]
    public function about(Request $request): JsonResponse
    {
        return new JsonResponse(['action' => 'about', 'locale' => $request->attributes->get('_locale')]);
    }

    #[Route('/dev-only', name: 'dev_only', env: 'dev')]
    public function devOnly(): JsonResponse
    {
        return new JsonResponse(['action' => 'dev_only']);
    }

    #[Route('/conditioned', name: 'conditioned', condition: "request.headers.get('X-Probe') == 'yes'")]
    public function conditioned(): JsonResponse
    {
        return new JsonResponse(['action' => 'conditioned']);
    }
}
