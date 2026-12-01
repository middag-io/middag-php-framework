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

use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Overrides the opted-out action without an attribute: the parent method's
 * opt-out does not carry over.
 *
 * @internal
 */
final class MethodOptOutOverridingChild extends MethodOptOutParent
{
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'child-override']);
    }
}
