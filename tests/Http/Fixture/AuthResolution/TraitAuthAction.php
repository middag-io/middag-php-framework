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
trait TraitAuthAction
{
    #[Auth(login: true)]
    public function traitAct(): JsonResponse
    {
        ++FccController::$calls;

        return new JsonResponse(['area' => 'trait-act']);
    }
}
