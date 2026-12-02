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
 * Declares the parent's capability again, under another scope.
 *
 * @internal
 */
#[Auth(login: true, capabilities: ['parent:cap'], context: 'module', instanceId: 9)]
final class SameCapOtherScopeChild extends CapParent
{
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'same-cap-other-scope']);
    }
}
