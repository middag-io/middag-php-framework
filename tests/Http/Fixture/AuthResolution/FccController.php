<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture\AuthResolution;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Middleware;
use Middag\Framework\Http\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Controller without a class-level #[Auth] whose actions declare their own.
 *
 * @internal
 */
final class FccController extends AbstractController
{
    use TraitAuthAction;

    public static int $calls = 0;

    #[Auth(login: true)]
    public function pubAuth(): JsonResponse
    {
        ++self::$calls;

        return new JsonResponse(['area' => 'pub-auth']);
    }

    #[Auth(login: true)]
    #[Middleware('fcc.middleware')]
    public function pubMw(): JsonResponse
    {
        ++self::$calls;

        return new JsonResponse(['area' => 'pub-mw']);
    }

    #[Auth(login: false)]
    public function open(): JsonResponse
    {
        ++self::$calls;

        return new JsonResponse(['area' => 'open']);
    }
}
