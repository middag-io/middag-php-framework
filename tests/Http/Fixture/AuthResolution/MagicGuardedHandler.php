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
 * Plain handler, not a controller, with a class-level #[Auth] and __call.
 *
 * @internal
 */
#[Auth(login: true)]
final class MagicGuardedHandler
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
}
