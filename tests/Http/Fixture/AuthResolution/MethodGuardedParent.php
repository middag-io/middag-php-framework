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
 * Parent whose action declares a method-level #[Auth].
 *
 * @internal
 */
class MethodGuardedParent extends AbstractController
{
    #[Auth(login: true, capabilities: ['parent:act'])]
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'parent']);
    }
}
