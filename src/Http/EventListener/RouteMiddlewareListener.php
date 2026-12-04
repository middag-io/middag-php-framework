<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\EventListener;

use Closure;
use LogicException;
use Middag\Framework\Http\Attribute\Middleware;
use Middag\Framework\Http\Contract\TwoPhaseRouteMiddlewareInterface;
use Middag\Framework\Http\Routing\RouteMiddlewareStack;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Route middleware in two phases over kernel events.
 *
 * {@see self::before()} runs on `kernel.controller` (priority 64), after the
 * access gate and before the action's arguments are resolved. It calls
 * `before()` outermost first; the first non-null Response refuses the request
 * through {@see RefuseController} and stops the loop. The instances whose
 * `before()` ran are stored in the request attribute
 * {@see self::ATTRIBUTE}.
 *
 * {@see self::after()} runs on `kernel.response` (priority 64), error
 * responses included, reads that attribute and calls `after()` innermost first.
 * A middleware that refused does not get `after()`; the outer ones do, on the
 * refusal response, as an onion would.
 *
 * The chain of a route is the `_middleware` route default (less
 * `_without_middleware`), then the `#[Middleware]` attributes of the action's
 * class lineage and method. Each class is resolved from the locator
 * `middag.route_middleware_locator`, one at a time as the loop reaches it, so a
 * refusal leaves later middleware unbuilt. There is no zero-argument `new`
 * fallback. `before()` receives the request the arguments are resolved from.
 *
 * @api
 */
final readonly class RouteMiddlewareListener
{
    /** Request attribute holding the instances whose `before()` ran. */
    public const string ATTRIBUTE = '_middag_route_middleware';

    public function __construct(
        private ContainerInterface $locator,
    ) {}

    #[AsEventListener(event: KernelEvents::CONTROLLER, method: 'before', priority: 64)]
    public function before(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        $ids = $this->ids($event);

        if ([] === $ids) {
            return;
        }

        $routeName = (string) $request->attributes->get('_route', '');
        $ran = [];

        foreach ($ids as $id) {
            $middleware = $this->resolve($id, $routeName);
            $response = $middleware->before($request);

            if ($response instanceof Response) {
                RefuseController::apply($event, $response);

                return;
            }

            $ran[] = $middleware;
            $request->attributes->set(self::ATTRIBUTE, $ran);
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, method: 'after', priority: 64)]
    public function after(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $ran = $request->attributes->get(self::ATTRIBUTE);

        if (!is_array($ran) || [] === $ran) {
            return;
        }

        // The phase runs once for this request, even if a listener re-dispatches.
        $request->attributes->remove(self::ATTRIBUTE);
        $response = $event->getResponse();

        foreach (array_reverse($ran) as $middleware) {
            if ($middleware instanceof TwoPhaseRouteMiddlewareInterface) {
                $response = $middleware->after($request, $response);
            }
        }

        $event->setResponse($response);
    }

    /**
     * @return list<string>
     */
    private function ids(ControllerEvent $event): array
    {
        $request = $event->getRequest();
        $routeName = (string) $request->attributes->get('_route', '');

        $stack = RouteMiddlewareStack::fromRouteDefaults($routeName, [
            RouteMiddlewareStack::MIDDLEWARE_DEFAULT => $request->attributes->get(RouteMiddlewareStack::MIDDLEWARE_DEFAULT, []),
            RouteMiddlewareStack::WITHOUT_MIDDLEWARE_DEFAULT => $request->attributes->get(RouteMiddlewareStack::WITHOUT_MIDDLEWARE_DEFAULT, []),
        ]);

        $controller = $event->getController();

        if (is_array($controller) && is_object($controller[0])) {
            $stack = $stack->append($this->attributeIds($controller[0], $controller[1]));
        } elseif (is_object($controller) && !$controller instanceof Closure) {
            $stack = $stack->append($this->attributeIds($controller, '__invoke'));
        }

        return $stack->ids();
    }

    private function resolve(string $id, string $routeName): TwoPhaseRouteMiddlewareInterface
    {
        if (!$this->locator->has($id)) {
            throw new LogicException(sprintf(
                'Route middleware "%s" declared on route "%s" is not in the middag.route_middleware_locator: register it as a service tagged "middag.route_middleware".',
                $id,
                $routeName,
            ));
        }

        $instance = $this->locator->get($id);

        if (!$instance instanceof TwoPhaseRouteMiddlewareInterface) {
            throw new LogicException(sprintf(
                'Route middleware "%s" declared on route "%s" must implement %s, got %s.',
                $id,
                $routeName,
                TwoPhaseRouteMiddlewareInterface::class,
                get_debug_type($instance),
            ));
        }

        return $instance;
    }

    /**
     * The `#[Middleware]` ids of an action: class level from the root ancestor
     * down (traits included), then method level the same way; the same id once,
     * at its outermost position.
     *
     * @return list<string>
     */
    private function attributeIds(object $controller, string $method): array
    {
        $class = new ReflectionClass($controller);

        $declarations = [
            ...array_reverse($this->classLineage($class)),
            ...array_reverse($this->methodPrototypes($class, $method)),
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
     * Every declaration of `$method` on the effective path, nearest first: in
     * each class its own body, then its traits (nested and aliased included).
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionMethod>
     */
    private function methodPrototypes(ReflectionClass $class, string $method): array
    {
        $found = [];

        for ($current = $class; $current instanceof ReflectionClass; $current = $current->getParentClass()) {
            if ($current->hasMethod($method)) {
                $declaration = $current->getMethod($method);

                if (0 === strcasecmp($declaration->getDeclaringClass()->getName(), $current->getName())) {
                    $found[] = $declaration;
                }
            }

            array_push($found, ...$this->traitMethodPrototypes($current, $method));
        }

        return $found;
    }

    /**
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionMethod>
     */
    private function traitMethodPrototypes(ReflectionClass $class, string $method): array
    {
        $found = [];
        $aliases = $class->getTraitAliases();

        foreach ($class->getTraits() as $trait) {
            $names = [$method];

            foreach ($aliases as $alias => $original) {
                [$traitName, $originalMethod] = explode('::', $original, 2);

                if (0 === strcasecmp($alias, $method) && 0 === strcasecmp($traitName, $trait->getName())) {
                    $names[] = $originalMethod;
                }
            }

            foreach (array_unique(array_map(strtolower(...), $names)) as $name) {
                if ($trait->hasMethod($name) && 0 === strcasecmp($trait->getMethod($name)->getDeclaringClass()->getName(), $trait->getName())) {
                    $found[] = $trait->getMethod($name);
                }
            }

            array_push($found, ...$this->traitMethodPrototypes($trait, $method));
        }

        return $found;
    }

    /**
     * The concrete class, its traits (nested included), then each parent class
     * and its traits, nearest first.
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionClass<object>>
     */
    private function classLineage(ReflectionClass $class): array
    {
        $found = [];

        for ($current = $class; $current instanceof ReflectionClass; $current = $current->getParentClass()) {
            $found[] = $current;
            array_push($found, ...$this->traitLineage($current));
        }

        return $found;
    }

    /**
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionClass<object>>
     */
    private function traitLineage(ReflectionClass $class): array
    {
        $found = [];

        foreach ($class->getTraits() as $trait) {
            $found[] = $trait;
            array_push($found, ...$this->traitLineage($trait));
        }

        return $found;
    }
}
