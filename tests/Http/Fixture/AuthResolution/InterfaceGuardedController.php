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
 * Implements an interface that carries #[Auth].
 *
 * @internal
 */
final class InterfaceGuardedController extends AbstractController implements AuthDeclaringInterface
{
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'interface']);
    }
}
