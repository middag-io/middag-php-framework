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

use Middag\Framework\Http\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Gets its #[Auth] and #[Middleware] only through a trait.
 *
 * @internal
 */
final class TraitGuardedController extends AbstractController
{
    use AuthDeclaringTrait;

    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'trait']);
    }
}
