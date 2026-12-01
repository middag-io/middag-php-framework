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
 * Declares a weaker #[Auth] than its parent: the nearest declaration wins.
 *
 * @internal
 */
#[Auth(login: false)]
final class WeakerChildController extends MiddleUnguarded
{
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'weaker']);
    }
}
