<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture\AuthResolution;

use Middag\Framework\Http\Attribute\Middleware;
use Middag\Framework\Http\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Parent that declares class-level and method-level #[Middleware].
 *
 * @internal
 */
#[Middleware('parent.class')]
class MiddlewareParent extends AbstractController
{
    #[Middleware('parent.method')]
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'parent']);
    }
}
