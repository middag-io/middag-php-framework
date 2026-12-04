<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver\Fixture;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A plain class with `#[Route]` only on a method: no `ControllerInterface`, no
 * `#[AsController]`, no class-level `#[Route]`.
 */
final class MethodRouteController
{
    #[Route('/greet')]
    public function greet(Greeter $greeter): Response
    {
        return new Response($greeter->greet());
    }
}
