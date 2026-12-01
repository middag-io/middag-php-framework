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
 * Guarded class whose action opts out at method level.
 *
 * @internal
 */
#[Auth(login: true, capabilities: ['parent:class'])]
class MethodOptOutParent extends AbstractController
{
    #[Auth(login: false)]
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'parent-opt-out']);
    }
}
