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
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Auth\DeclarationScope;
use Middag\Framework\Http\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * A requirement that states its own options and claims a declaration scope,
 * under a declaration scoped to course 7.
 *
 * @internal
 */
#[Auth(
    login: true,
    context: 'course',
    instanceId: 7,
    requirements: [
        new CapabilityRequirement(
            reference: new CapabilityReference('explicit:cap'),
            options: ['contextlevel' => 'user', 'instanceid' => 3],
            declarationScope: new DeclarationScope('block', 1),
        ),
    ],
)]
final class ScopeClaimingController extends AbstractController
{
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'scope-claiming']);
    }
}
