<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Controller fixture for the order of the access gate and the platform hook:
 * each action reports what reached it.
 *
 * @internal
 */
final class PlatformAuthController extends AbstractController
{
    public bool $platformCheck = true;

    public function relaxPlatformCheck(): void
    {
        $this->platformCheck = false;
    }

    #[Auth(login: false)]
    #[PlatformCheckOptOut]
    public function publicOptOut(): JsonResponse
    {
        return $this->report();
    }

    #[Auth(login: true)]
    #[PlatformCheckOptOut]
    public function protectedOptOut(): JsonResponse
    {
        return $this->report();
    }

    #[PlatformCheckOptOut]
    public function undeclaredOptOut(): JsonResponse
    {
        return $this->report();
    }

    #[Auth(login: false)]
    public function publicDefault(): JsonResponse
    {
        return $this->report();
    }

    private function report(): JsonResponse
    {
        return new JsonResponse(['platformCheck' => $this->platformCheck]);
    }
}
