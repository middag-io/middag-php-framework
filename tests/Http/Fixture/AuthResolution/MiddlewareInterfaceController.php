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

use Middag\Framework\Http\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Implements an interface that carries #[Middleware].
 *
 * @internal
 */
final class MiddlewareInterfaceController extends AbstractController implements MiddlewareDeclaringInterface
{
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'middleware-interface']);
    }
}
