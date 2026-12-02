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
use Middag\Framework\Http\Auth\CapabilityReference;
use Middag\Framework\Http\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * One key under two hosts.
 *
 * @internal
 */
#[Auth(login: true, requirements: [new CapabilityReference('shared:cap', 'moodle'), new CapabilityReference('shared:cap', 'wordpress')])]
final class TwoHostsOneKeyController extends AbstractController
{
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'two-hosts']);
    }
}
