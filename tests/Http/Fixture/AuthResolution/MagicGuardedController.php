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
 * Guarded controller whose actions answer through __call and __callStatic.
 *
 * @internal
 */
#[Auth(login: true)]
final class MagicGuardedController extends AbstractController
{
    public static int $calls = 0;

    /**
     * @param array<int, mixed> $arguments
     */
    public function __call(string $name, array $arguments): JsonResponse
    {
        ++self::$calls;

        return new JsonResponse(['area' => $name]);
    }

    /**
     * @param array<int, mixed> $arguments
     */
    public static function __callStatic(string $name, array $arguments): JsonResponse
    {
        ++self::$calls;

        return new JsonResponse(['area' => $name]);
    }
}
