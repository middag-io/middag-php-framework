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
 * Overrides a protected parent action and opts out on it, in its own body.
 *
 * @internal
 */
final class MethodOptOutOverProtectedMethod extends MethodGuardedParent
{
    #[Auth(login: false)]
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'method-opt-out-override']);
    }
}
