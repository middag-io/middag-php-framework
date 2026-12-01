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
 * Opts out at class level and overrides a protected parent action without an attribute.
 *
 * @internal
 */
#[Auth(login: false)]
final class ClassOptOutOverridingProtectedMethod extends MethodGuardedParent
{
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'class-opt-out-override']);
    }
}
