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
 * Class-level #[Route] env: every route of the class exists only in `dev`.
 *
 * @internal
 */
#[Route('/dev-tools', name: 'dev_tools.', env: 'dev')]
final class DevToolsController
{
    #[Route('/status', name: 'status')]
    public function status(): JsonResponse
    {
        return new JsonResponse(['action' => 'dev_tools.status']);
    }
}
