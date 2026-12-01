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
 * Opts out in its own class body while an ancestor class and a trait protect,
 * and no declaration of the action protects: the explicit exit applies.
 *
 * @internal
 */
#[Auth(login: false)]
final class ConcreteOptOutOverInheritedClassProtection extends GrandGuarded
{
    use AuthDeclaringTrait;

    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'explicit-exit']);
    }
}
