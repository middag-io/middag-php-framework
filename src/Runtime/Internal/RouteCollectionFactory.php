<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime\Internal;

use Middag\Framework\Http\Routing\RouteEnvironment;
use Middag\Framework\Http\Routing\RouteLoader;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Builds the route collection of the standalone composition from the
 * controller services of the container (the classes discovery tagged), with
 * the framework's {@see RouteLoader}. No directory is scanned.
 *
 * @internal
 */
final class RouteCollectionFactory
{
    /**
     * @param array<string, string> $controllerClasses controller service id => class
     */
    public static function create(ContainerInterface $controllers, array $controllerClasses, string $environment): RouteCollection
    {
        $routes = new RouteCollection();
        $loader = new RouteLoader(RouteEnvironment::fromFrameworkEnvironment($environment));

        foreach (array_unique(array_values($controllerClasses)) as $class) {
            if (class_exists($class) && self::hasRoute(new ReflectionClass($class))) {
                $loader->loadRoutes($routes, $controllers, $class);
            }
        }

        return $routes;
    }

    /**
     * @param ReflectionClass<object> $class
     */
    private static function hasRoute(ReflectionClass $class): bool
    {
        if ($class->isAbstract()) {
            return false;
        }

        if ([] !== $class->getAttributes(Route::class)) {
            return true;
        }

        foreach ($class->getMethods() as $method) {
            if ([] !== $method->getAttributes(Route::class)) {
                return true;
            }
        }

        return false;
    }
}
