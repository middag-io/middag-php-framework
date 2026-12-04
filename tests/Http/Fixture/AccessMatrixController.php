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

/**
 * One action for each way a route declares its access, for the access matrix.
 *
 * @internal
 */
final class AccessMatrixController extends AbstractController
{
    public function undeclared(): JsonResponse
    {
        return new JsonResponse(['area' => 'undeclared']);
    }

    #[Auth]
    public function login(): JsonResponse
    {
        return new JsonResponse(['area' => 'login']);
    }

    #[Auth(login: false)]
    public function optOut(): JsonResponse
    {
        return new JsonResponse(['area' => 'opt-out']);
    }

    #[Auth(capabilities: ['site:manage'])]
    public function capability(): JsonResponse
    {
        return new JsonResponse(['area' => 'capability']);
    }
}
