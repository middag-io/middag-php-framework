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
 * Two definition objects of one key with different options.
 *
 * @internal
 */
#[Auth(login: true, requirements: [new ScopedTestDefinition('course', 1), new ScopedTestDefinition('module', 2)])]
final class TwoDefinitionsOneKeyController extends AbstractController
{
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'two-definitions']);
    }
}
