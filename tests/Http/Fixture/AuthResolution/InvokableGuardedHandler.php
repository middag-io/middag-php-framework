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
 * Invokable handler that is not a controller and declares #[Auth].
 *
 * @internal
 */
#[Auth(login: true)]
final class InvokableGuardedHandler
{
    public static int $calls = 0;

    public function __invoke(): JsonResponse
    {
        ++self::$calls;

        return new JsonResponse(['area' => 'invokable-handler']);
    }
}
