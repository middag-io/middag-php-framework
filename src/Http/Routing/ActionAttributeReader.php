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

use Closure;
use LogicException;
use Middag\Framework\Http\Attribute\Middleware;
use Middag\Framework\Http\Contract\ControllerInterface;
use Middag\Framework\Http\Security\AccessRequirementReader;
use ReflectionClass;
use ReflectionFunction;

/**
 * Reads the `#[Middleware]` declarations of an action along its whole effective
 * path ({@see ActionPath}): the executed method and its prototypes, the
 * concrete class, its ancestors and their traits, nested traits included.
 *
 * It serves the route middleware listener and the route loader. `#[Auth]` is
 * not read here: {@see AccessRequirementReader}
 * is the only reader of it. The class is public so a test (or an adapter
 * listener) asks it instead of reflecting into a kernel.
 *
 * @api
 */
final readonly class ActionAttributeReader
{
    private ActionPath $path;

    public function __construct()
    {
        $this->path = new ActionPath();
    }

    /**
     * Read the middleware ids declared via #[Middleware] on an action.
     *
     * Class-level declarations come first (outermost), then method-level, each in
     * declaration order; the attribute is repeatable so several accumulate.
     * Both levels accumulate along the whole path, never replace: class-level
     * from the root ancestor down to the controller (traits included), then
     * method-level from the root ancestor's declaration of the action down to
     * the executed one (trait methods and aliases included). The same id is kept
     * once, at its outermost position; {@see RouteMiddlewareStack} owns the merge
     * with the route-default chain. An interface that declares #[Middleware] is
     * refused.
     *
     * @return list<string>
     */
    public function middlewareIds(object|string $controller, string $method): array
    {
        $this->path->refuseInterfaceAttribute($controller, $method, Middleware::class);

        $class = ControllerReflection::of($controller);

        // Root first: the lineage is nearest first, so it is walked in reverse.
        $declarations = [
            ...array_reverse($this->path->classLineage($class)),
            ...array_reverse($this->path->methodPrototypes($class, $method)),
        ];

        $ids = [];

        foreach ($declarations as $declaration) {
            foreach ($declaration->getAttributes(Middleware::class) as $attribute) {
                foreach ($attribute->newInstance()->middleware as $id) {
                    if (!in_array($id, $ids, true)) {
                        $ids[] = $id;
                    }
                }
            }
        }

        return $ids;
    }

    /**
     * The `[object-or-class, method]` an action the kernel is about to call
     * stands for, so its attributes can be read, or null for an anonymous
     * closure (it has no attributes of its own on a path).
     *
     * - `[object, method]`, an invokable object and `'Class::method'` (the
     *   shape Symfony's resolver returns for a static action) read as they are;
     * - a named closure bound to a controller (a first-class callable of one of
     *   its actions, `__call` included) stands for `[controller, action]`;
     * - a closure, or a function routed by name, that declares `#[Middleware]`
     *   is refused: the declaration would be silently ignored;
     * - a named closure of a controller class (static actions,
     *   `__callStatic`) is refused: it has no instance to read.
     *
     * @return null|array{0: object|string, 1: string}
     *
     * @throws LogicException
     */
    public function actionOf(mixed $controller): ?array
    {
        if (is_string($controller) && str_contains($controller, '::')) {
            [$class, $method] = explode('::', $controller, 2);

            return '' !== $class && '' !== $method ? [$class, $method] : null;
        }

        if (is_array($controller) && 2 === count($controller) && (is_object($controller[0]) || is_string($controller[0])) && is_string($controller[1])) {
            return [$controller[0], $controller[1]];
        }

        if ($controller instanceof Closure) {
            return $this->closureAction($controller);
        }

        if (is_object($controller) && method_exists($controller, '__invoke')) {
            return [$controller, '__invoke'];
        }

        // A named function routed by its name has no path the middleware
        // listener can read either: refuse a #[Middleware] on it as on a closure.
        if (is_string($controller) && function_exists($controller) && [] !== (new ReflectionFunction($controller))->getAttributes(Middleware::class)) {
            throw new LogicException(sprintf('The function %s() declares #[Middleware], which is read only on a controller action; declare the middleware on a controller action or in the route defaults.', $controller));
        }

        return null;
    }

    /**
     * @return null|array{0: object|string, 1: string}
     */
    private function closureAction(Closure $closure): ?array
    {
        $function = new ReflectionFunction($closure);
        $name = $function->getName();
        $bound = $function->getClosureThis();
        $scope = $function->getClosureCalledClass() ?? $function->getClosureScopeClass();
        $named = !$function->isAnonymous();

        // A named closure bound to a controller is one of its actions.
        if ($named && $bound instanceof ControllerInterface) {
            return [$bound, $name];
        }

        // A closure is not on a path the middleware listener can read, so a
        // #[Middleware] declared on one would be silently ignored: refuse it.
        if ([] !== $function->getAttributes(Middleware::class)) {
            throw new LogicException('A closure handler declares #[Middleware], which is read only on a controller action; declare the middleware on a controller action or in the route defaults.');
        }

        // A named closure of a controller class (a static action, `__callStatic`)
        // has no instance, so its #[Middleware] cannot be read: refuse it.
        if ($named && $scope instanceof ReflectionClass && $scope->implementsInterface(ControllerInterface::class)) {
            throw new LogicException(sprintf(
                'Closure of %s::%s() cannot be read for its #[Middleware]; route it as [object, method] on a %s instance or protect the route with middleware.',
                $scope->getName(),
                $name,
                ControllerInterface::class,
            ));
        }

        return null;
    }
}
