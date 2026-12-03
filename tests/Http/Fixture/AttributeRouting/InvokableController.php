<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture\AttributeRouting;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Invokable controller with #[Route] only on the class.
 *
 * @internal
 */
#[Route('/invoke', name: 'invoke')]
final class InvokableController
{
    public function __invoke(): JsonResponse
    {
        return new JsonResponse(['action' => 'invoke']);
    }
}
