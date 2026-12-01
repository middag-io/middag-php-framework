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
 * Protected class with one action that opts out in its own body.
 *
 * @internal
 */
#[Auth(login: true, capabilities: ['concrete:cap'])]
final class ConcreteMethodOptOut extends GrandGuarded
{
    #[Auth(login: false)]
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'concrete-opt-out']);
    }
}
