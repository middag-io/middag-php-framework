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
 * Class-level host, schemes, condition and options, with one method that
 * overrides the host and the condition.
 *
 * @internal
 */
#[Route('/admin', name: 'admin_', options: ['group' => 'admin'], host: 'admin.example.test', schemes: ['https'], condition: 'context.getMethod() == "GET"')]
final class HostGroupController
{
    #[Route('/dashboard', name: 'dashboard')]
    public function dashboard(): JsonResponse
    {
        return new JsonResponse(['action' => 'dashboard']);
    }

    #[Route('/reports', name: 'reports', host: 'reports.example.test', condition: 'true')]
    public function reports(): JsonResponse
    {
        return new JsonResponse(['action' => 'reports']);
    }
}
