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

use LogicException;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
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
 * A route condition needs symfony/expression-language at match time. Symfony
 * reports its absence only when a request reaches the route; this loader
 * reports it when the route is loaded, with Symfony's message, so a missing
 * package fails as soon as the routes load, before any request reaches the
 * route.
 *
 * @internal
 */
final class AttributeRouteControllerLoader extends AttributeClassLoader
{
    /**
     * @param null|string $env                         the route environment, as in Symfony's loader
     * @param null|bool   $expressionLanguageAvailable whether symfony/expression-language is
     *                                                 installed; null detects it
     */
    public function __construct(
        ?string $env = null,
        private readonly ?bool $expressionLanguageAvailable = null,
    ) {
        parent::__construct($env);
    }

    /**
     * @param ReflectionClass<object> $class
     *
     * @throws LogicException when the route has a condition and symfony/expression-language is not installed
     */
    protected function configureRoute(Route $route, ReflectionClass $class, ReflectionMethod $method, object $attr): void
    {
        if ('' !== $route->getCondition() && !($this->expressionLanguageAvailable ?? class_exists(ExpressionLanguage::class))) {
            throw new LogicException('Unable to use expressions as the Symfony ExpressionLanguage component is not installed. Try running "composer require symfony/expression-language".');
        }

        $route->setDefault('_controller', [$class->getName(), $method->getName()]);
    }
}
