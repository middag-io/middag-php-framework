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
 * Plain class with a static handler that declares #[Auth]: the kernel cannot
 * apply it, so it must refuse the route instead of running it unchecked.
 *
 * @internal
 */
final class StaticAuthHandler
{
    public static int $calls = 0;

    #[Auth(login: true)]
    public static function run(): JsonResponse
    {
        ++self::$calls;

        return new JsonResponse(['area' => 'static']);
    }
}
