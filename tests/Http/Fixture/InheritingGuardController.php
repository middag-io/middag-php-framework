<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture;

use Middag\Framework\Http\Attribute\Auth;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Controller fixture without its own class-level #[Auth]: it inherits the
 * login requirement of {@see GuardedBaseController}.
 *
 * @internal
 */
final class InheritingGuardController extends GuardedBaseController
{
    public function inherited(): JsonResponse
    {
        return new JsonResponse(['area' => 'inherited']);
    }

    #[Auth(login: false)]
    public function openOverride(): JsonResponse
    {
        return new JsonResponse(['area' => 'open-override']);
    }
}
