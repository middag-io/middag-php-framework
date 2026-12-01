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

use Middag\Framework\Http\Attribute\Auth;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Trait whose action declares a method-level #[Auth].
 *
 * @internal
 */
trait GuardedActionTrait
{
    #[Auth(login: true, capabilities: ['trait:method'])]
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'trait-method']);
    }

    #[Auth(login: true, capabilities: ['trait:aliased'])]
    public function original(): JsonResponse
    {
        return new JsonResponse(['area' => 'trait-aliased']);
    }
}
