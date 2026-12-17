<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture\RouteSource;

use Middag\Framework\Http\Contract\RouteLoaderInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * A route source of the kind the contract supports: an `@api`
 * {@see RouteLoaderInterface} that is asked for its routes while the router is
 * being built, and that discovers them its own way rather than from a
 * `#[Route]` attribute. The contract is the moment, not the mechanism.
 *
 * @internal
 */
final class WarmUpRouteLoader implements RouteLoaderInterface
{
    public const string ROUTE_NAME = 'warmup.ping';

    public function loadRoutes(RouteCollection $collection, ContainerInterface $container, ?string $className): void
    {
        $collection->add(self::ROUTE_NAME, new Route(
            '/warm-up/ping/{name}',
            ['_controller' => [PingController::class, 'ping'], 'name' => 'world'],
            ['name' => '[a-z]+'],
            [],
            '',
            [],
            ['GET'],
        ));
    }
}
