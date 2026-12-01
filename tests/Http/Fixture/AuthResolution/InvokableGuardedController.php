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
 * Invokable controller with a class-level #[Auth].
 *
 * @internal
 */
#[Auth(login: true)]
final class InvokableGuardedController extends AbstractController
{
    public static int $calls = 0;

    public function __invoke(): JsonResponse
    {
        ++self::$calls;

        return new JsonResponse(['area' => 'invokable-controller']);
    }
}
