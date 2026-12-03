<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Routing;

use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Routing\Loader\AttributeClassLoader;
use Symfony\Component\Routing\Route;

/**
 * Reads #[Route] attributes with Symfony's AttributeClassLoader and points
 * each route at its controller action.
 *
 * Every argument of the attribute (methods, requirements, defaults, host,
 * schemes, condition, options, utf8, priority, aliases, localized paths, env)
 * and the class-level #[Route] are handled by Symfony itself. The only part
 * this class decides is the `_controller` default: the array
 * `[class, method]`, which host adapters destructure. An invokable class with
 * #[Route] only on the class gets `[class, '__invoke']`.
 *
 * @internal
 */
final class AttributeRouteControllerLoader extends AttributeClassLoader
{
    /**
     * @param ReflectionClass<object> $class
     */
    protected function configureRoute(Route $route, ReflectionClass $class, ReflectionMethod $method, object $attr): void
    {
        $route->setDefault('_controller', [$class->getName(), $method->getName()]);
    }
}
