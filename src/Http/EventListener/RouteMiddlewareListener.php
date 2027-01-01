<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\EventListener;

use LogicException;
use Middag\Framework\Http\Contract\RouteMiddlewareInterface;
use Middag\Framework\Http\Routing\ActionAttributeReader;
use Middag\Framework\Http\Routing\RouteMiddlewareStack;
use Psr\Container\ContainerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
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
 * refusal response, as an onion would. An `after()` that throws turns the
 * response into an error response, and the outer ones get `after()` on it.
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

    /**
     * @internal only the kernel builds it
     */
    public function __construct(
        private ContainerInterface $locator,
        private ActionAttributeReader $reader = new ActionAttributeReader(),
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

        $response = $event->getResponse();

        // Innermost first. Each instance leaves the attribute as its `after()`
        // starts, so the phase runs once per instance, even if a listener
        // re-dispatches; and if an `after()` throws, the `kernel.response` of
        // the error response still runs the outer ones that are left.
        while ([] !== $ran) {
            $middleware = array_pop($ran);

            if ([] === $ran) {
                $request->attributes->remove(self::ATTRIBUTE);
            } else {
                $request->attributes->set(self::ATTRIBUTE, $ran);
            }

            if ($middleware instanceof RouteMiddlewareInterface) {
                $response = $middleware->after($request, $response);
            }
        }

        $event->setResponse($response);
    }

    /**
     * The chain of the route: the route defaults, which are read and then
     * removed so they never reach a handler argument, then the attributes of
     * the action.
     *
     * @return list<string>
     */
    private function ids(ControllerEvent $event): array
    {
        $request = $event->getRequest();
        $routeName = (string) $request->attributes->get('_route', '');

        $defaults = [
            RouteMiddlewareStack::MIDDLEWARE_DEFAULT => $request->attributes->get(RouteMiddlewareStack::MIDDLEWARE_DEFAULT, []),
            RouteMiddlewareStack::WITHOUT_MIDDLEWARE_DEFAULT => $request->attributes->get(RouteMiddlewareStack::WITHOUT_MIDDLEWARE_DEFAULT, []),
        ];

        $this->stripRouteDefaults($request);

        $stack = RouteMiddlewareStack::fromRouteDefaults($routeName, $defaults);
        $target = $this->reader->actionOf($event->getController());

        if (null !== $target) {
            $stack = $stack->append($this->reader->middlewareIds($target[0], $target[1]));
        }

        return $stack->ids();
    }

    /**
     * Removes the kernel-only route defaults from the attributes and from
     * `_route_params`, as the router listener put them there.
     */
    private function stripRouteDefaults(Request $request): void
    {
        $names = [RouteMiddlewareStack::MIDDLEWARE_DEFAULT, RouteMiddlewareStack::WITHOUT_MIDDLEWARE_DEFAULT];

        foreach ($names as $name) {
            $request->attributes->remove($name);
        }

        $params = $request->attributes->get('_route_params');

        if (is_array($params)) {
            $request->attributes->set('_route_params', array_diff_key($params, array_flip($names)));
        }
    }

    private function resolve(string $id, string $routeName): RouteMiddlewareInterface
    {
        if (!$this->locator->has($id)) {
            // An id that names a class which is not a route middleware is a
            // contract breach; any other id is simply unknown to the locator.
            if (class_exists($id) && !is_subclass_of($id, RouteMiddlewareInterface::class)) {
                throw new LogicException(sprintf(
                    'Route middleware "%s" declared on route "%s" must implement %s.',
                    $id,
                    $routeName,
                    RouteMiddlewareInterface::class,
                ));
            }

            throw new LogicException(sprintf(
                'Route middleware "%s" declared on route "%s" cannot be resolved: it is not in the middag.route_middleware_locator. Register it as a service tagged "middag.route_middleware".',
                $id,
                $routeName,
            ));
        }

        $instance = $this->locator->get($id);

        if (!$instance instanceof RouteMiddlewareInterface) {
            throw new LogicException(sprintf(
                'Route middleware "%s" declared on route "%s" must implement %s, got %s.',
                $id,
                $routeName,
                RouteMiddlewareInterface::class,
                get_debug_type($instance),
            ));
        }

        return $instance;
    }
}
