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

use Middag\Framework\Http\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Gets its #[Auth] through a trait that uses another trait.
 *
 * @internal
 */
final class NestedTraitController extends AbstractController
{
    use OuterAuthTrait;

    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'nested-trait']);
    }
}
