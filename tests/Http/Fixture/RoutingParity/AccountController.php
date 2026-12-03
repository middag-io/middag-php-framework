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
 * A controller whose class-level #[Route] restricts host, scheme and methods
 * for every action.
 *
 * @internal
 */
#[Route('/account', name: 'account.', host: 'account.example.test', methods: ['GET'], schemes: ['https'])]
final class AccountController
{
    #[Route('/profile', name: 'profile')]
    public function profile(): JsonResponse
    {
        return new JsonResponse(['action' => 'profile']);
    }
}
