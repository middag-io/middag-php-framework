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
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Adds its own class-level and method-level #[Middleware] on top of the parent's.
 *
 * @internal
 */
#[Middleware('child.class')]
final class MiddlewareChildOwn extends MiddlewareParent
{
    #[Middleware('child.method')]
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'child-own']);
    }
}
