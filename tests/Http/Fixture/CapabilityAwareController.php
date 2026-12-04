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
 * Controller fixture that declares two capability requirements with `#[Auth]`
 * and carries no access code of its own.
 *
 * @internal
 */
final class CapabilityAwareController extends AbstractController
{
    #[Auth(requirements: ['moodle/course:view', 'mod/quiz:attempt'])]
    public function guarded(): JsonResponse
    {
        return new JsonResponse(['ran' => true]);
    }
}
