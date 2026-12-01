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

use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Overrides the guarded action without an attribute of its own.
 *
 * @internal
 */
final class MethodOverridingChild extends MethodGuardedParent
{
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'child']);
    }
}
