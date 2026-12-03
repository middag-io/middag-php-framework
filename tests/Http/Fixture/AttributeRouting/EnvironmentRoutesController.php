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
 * Method-level #[Route] env: one route per environment, one for two of them
 * and one without env.
 *
 * @internal
 */
final class EnvironmentRoutesController
{
    #[Route('/env/dev', name: 'env.dev', env: 'dev')]
    public function dev(): JsonResponse
    {
        return new JsonResponse(['action' => 'env.dev']);
    }

    #[Route('/env/prod', name: 'env.prod', env: 'prod')]
    public function prod(): JsonResponse
    {
        return new JsonResponse(['action' => 'env.prod']);
    }

    #[Route('/env/dev-or-test', name: 'env.dev_or_test', env: ['dev', 'test'])]
    public function devOrTest(): JsonResponse
    {
        return new JsonResponse(['action' => 'env.dev_or_test']);
    }

    #[Route('/env/any', name: 'env.any')]
    public function any(): JsonResponse
    {
        return new JsonResponse(['action' => 'env.any']);
    }
}
