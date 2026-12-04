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

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A routed controller whose action declares login, for the boot check that
 * names the route and the class.
 *
 * @internal
 */
final class RoutedGuardedController extends AbstractController
{
    #[Route('/secret-area', name: 'secret_area')]
    #[Auth]
    public function secret(): JsonResponse
    {
        return new JsonResponse(['area' => 'secret']);
    }

    #[Route('/restricted-area', name: 'restricted_area')]
    #[Auth(capabilities: ['site:manage'])]
    public function restricted(): JsonResponse
    {
        return new JsonResponse(['area' => 'restricted']);
    }
}
