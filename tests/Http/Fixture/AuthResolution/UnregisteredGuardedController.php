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
use Middag\Framework\Http\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Guarded controller that is not registered in the container.
 *
 * @internal
 */
#[Auth(login: true)]
final class UnregisteredGuardedController extends AbstractController
{
    public static int $calls = 0;

    public function act(): JsonResponse
    {
        ++self::$calls;

        return new JsonResponse(['area' => 'unregistered']);
    }

    public static function staticAct(): JsonResponse
    {
        ++self::$calls;

        return new JsonResponse(['area' => 'unregistered-static']);
    }
}
