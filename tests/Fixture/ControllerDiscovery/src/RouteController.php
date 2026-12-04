<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\ControllerDiscovery\src;

use Symfony\Component\Routing\Attribute\Route;

/**
 * @internal
 */
#[Route('/r')]
final class RouteController
{
    public function __invoke(): string
    {
        return 'RouteController';
    }
}
