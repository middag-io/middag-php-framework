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
use Middag\Framework\Http\Attribute\Cors;
use Middag\Framework\Http\Routing\ActionPath;
use Middag\Framework\Http\Routing\RedirectingUrlMatcher;
use Psr\Container\ContainerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

/**
 * Applies the per-route `#[Cors]` policy through two kernel events.
 *
 * {@see self::onRequest()} (`kernel.request`, priority 250) answers a CORS
 * preflight before authentication, the session and the router. The listener
 * finds the policy itself: it matches the path with the requested method
 * (`Access-Control-Request-Method`) and reads the `#[Cors]` attribute of the
 * matched action. A route without `#[Cors]` gets no preflight answer and the
 * request goes on through normal matching. A preflight the policy refuses (an
 * origin or method outside it) is still a 204, with no `Access-Control-Allow-*`
 * header, so the browser blocks the actual request.
 *
 * {@see self::onResponse()} (`kernel.response`, priority -15) adds the headers of the route policy, or of the global policy for a route without one,
 * and `Vary: Origin` to the actual response, an error response built
 * from an exception included (401, 422, 500). It only adds `Access-Control-*`
 * and `Vary`, so it does not depend on the order against `Response::prepare()`.
 * It runs below Symfony 7.4's `CacheAttributeListener` (-10), which skips a
 * `#[Cache(vary: ...)]` when the response already has a `Vary` header, and above
 * the Inertia `addVary` (-20).
 *
 * @api
 */
final readonly class CorsListener
{
    /** The optional service id of the global policy: a `Cors` that adds response headers to a route without `#[Cors]`. */
    public const string GLOBAL_POLICY_ID = 'middag.cors.global_policy';

    /** The attribute of a preflight that this listener answered. */
    private const string ANSWERED = '_middag_cors_preflight';

    /**
     * @internal only the kernel builds it
     *
     * @param null|ContainerInterface $controllers       where the actual response finds a `_controller` that is a service id and not a class, when the class map does not name it
     * @param array<string, string>   $controllerClasses controller service id => class, so a preflight reads `#[Cors]` from the class and never builds the controller
     * @param null|Cors               $global            the global policy: response headers for a route without `#[Cors]`, never a preflight answer
     */
    public function __construct(
        private RouteCollection $routes,
        private RequestContext $context,
        private ?ContainerInterface $controllers = null,
        private array $controllerClasses = [],
        private ?Cors $global = null,
    ) {}

    #[AsEventListener(event: KernelEvents::REQUEST, method: 'onRequest', priority: 250)]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $origin = $request->headers->get('Origin');
        $requested = strtoupper(trim((string) $request->headers->get('Access-Control-Request-Method', '')));

        if ('OPTIONS' !== $request->getRealMethod() || null === $origin || '' === $origin
            || 1 !== preg_match('/^[!#$%&\'*+.^_`|~0-9A-Z-]+$/', $requested)) {
            return;
        }

        $cors = $this->policyFor($request, $requested);

        if (!$cors instanceof Cors) {
            return;
        }

        $response = new Response('', Response::HTTP_NO_CONTENT);
        $this->applyPreflight($cors, $requested, $request, $response);

        $request->attributes->set(self::ANSWERED, true);
        $event->setResponse($response);
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, method: 'onResponse', priority: -15)]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();

        // The answer of a preflight is the one of its route. It has no action
        // here, so the global policy would write over it.
        if (true === $request->attributes->get(self::ANSWERED)) {
            return;
        }

        $target = $this->target($request->attributes->get('_controller'));
        $cors = (null === $target ? null : $this->resolve($target[0], $target[1])) ?? $this->global;

        if ($cors instanceof Cors) {
            $this->apply($cors, $request, $event->getResponse());
        }
    }

    /**
     * The `#[Cors]` of the action the preflight is for, or null when there is
     * none (no matching route, a redirect-only match, no attribute).
     *
     * The route is matched by path with the requested method, as the actual
     * request will be, and route conditions see a copy of the preflight with
     * that method.
     */
    private function policyFor(Request $request, string $requested): ?Cors
    {
        $probe = $request->duplicate();
        $probe->setMethod($requested);

        $previous = clone $this->context;
        $this->context->fromRequest($request);
        $this->context->setMethod($requested);

        try {
            $parameters = (new RedirectingUrlMatcher($this->routes, $this->context))->matchRequest($probe);
        } catch (MethodNotAllowedException|ResourceNotFoundException) {
            return null;
        } finally {
            $this->restore($previous);
        }

        // A path the actual request reaches only through a redirect (another
        // scheme, a trailing slash) is no match for the preflight.
        if (isset($parameters[RedirectingUrlMatcher::REDIRECT_URL])) {
            return null;
        }

        // A preflight never builds the controller: it is anonymous and runs
        // before the gate.
        $target = $this->target($parameters['_controller'] ?? null, false);

        return null === $target ? null : $this->resolve($target[0], $target[1]);
    }

    private function restore(RequestContext $previous): void
    {
        $this->context->setMethod($previous->getMethod());
        $this->context->setHost($previous->getHost());
        $this->context->setScheme($previous->getScheme());
        $this->context->setHttpPort($previous->getHttpPort());
        $this->context->setHttpsPort($previous->getHttpsPort());
        $this->context->setBaseUrl($previous->getBaseUrl());
        $this->context->setPathInfo($previous->getPathInfo());
        $this->context->setQueryString($previous->getQueryString());
    }

    /**
     * The class (or service) and the method whose `#[Cors]` governs a matched
     * `_controller`, without running it. A class is reflected by name, and so
     * is a service id the class map names. Only for the actual response, a
     * service id the map does not name is fetched from the container (the
     * kernel has built that controller already).
     *
     * @return null|array{0: object|string, 1: string}
     */
    private function target(mixed $controller, bool $instantiate = true): ?array
    {
        if (is_string($controller)) {
            $controller = str_contains($controller, '::') ? explode('::', $controller, 2) : [$controller, '__invoke'];
        } elseif (is_object($controller) && !$controller instanceof Closure) {
            $controller = [$controller, '__invoke'];
        }

        if (!is_array($controller) || 2 !== count($controller) || !is_string($controller[1])) {
            return null;
        }

        [$class, $method] = $controller;

        if (is_string($class) && !class_exists($class)) {
            if (isset($this->controllerClasses[$class]) && class_exists($this->controllerClasses[$class])) {
                return [$this->controllerClasses[$class], $method];
            }

            if (!$instantiate || !$this->controllers instanceof ContainerInterface || !$this->controllers->has($class)) {
                return null;
            }

            $class = $this->controllers->get($class);
        }

        return is_object($class) || is_string($class) ? [$class, $method] : null;
    }

    private function apply(Cors $cors, Request $request, Response $response): void
    {
        $allowOrigin = $this->allowOrigin($cors, $request, $response);

        if ($allowOrigin === null) {
            return;
        }

        $headers = $response->headers;

        if ($cors->credentials) {
            $headers->set('Access-Control-Allow-Credentials', 'true');
        }

        if ($cors->exposeHeaders !== []) {
            $headers->set('Access-Control-Expose-Headers', implode(', ', $cors->exposeHeaders));
        }
    }

    /**
     * Answer a preflight for a route that carries `#[Cors]`.
     *
     * `Access-Control-Allow-Methods` lists the attribute's methods, or the
     * requested method when the attribute lists none (the route itself matched
     * it). A requested method outside the attribute's list, like an origin
     * outside its origins, gets no CORS header.
     */
    private function applyPreflight(Cors $cors, string $requestedMethod, Request $request, Response $response): void
    {
        $methods = array_map(strtoupper(...), $cors->methods);

        if ($methods !== [] && !in_array($requestedMethod, $methods, true)) {
            return;
        }

        if ($this->allowOrigin($cors, $request, $response) === null) {
            return;
        }

        $headers = $response->headers;
        $headers->set('Access-Control-Allow-Methods', implode(', ', $methods !== [] ? $methods : [$requestedMethod]));

        if ($cors->headers !== []) {
            $headers->set('Access-Control-Allow-Headers', implode(', ', $cors->headers));
        }

        if ($cors->credentials) {
            $headers->set('Access-Control-Allow-Credentials', 'true');
        }

        if ($cors->maxAge !== null) {
            $headers->set('Access-Control-Max-Age', (string) $cors->maxAge);
        }
    }

    /**
     * The `#[Cors]` of an action, the nearest one ({@see ActionPath::nearest()}).
     * One that a child class lost would leave the action to the global policy,
     * which may be wider. An action answered by `__call` has no method to carry
     * one.
     */
    private function resolve(object|string $controller, string $method): ?Cors
    {
        return (new ActionPath())->nearest($controller, $method, Cors::class);
    }

    /**
     * Set `Access-Control-Allow-Origin` and return its value, or null when the
     * origin is not allowed or the request has no `Origin`. A policy with specific origins makes the response
     * vary on `Origin` either way, so a cache never serves one origin's answer
     * to another.
     */
    private function allowOrigin(Cors $cors, Request $request, Response $response): ?string
    {
        if (in_array('*', $cors->origins, true)) {
            // A request without an Origin is not a CORS request: no header,
            // even from a wildcard policy, as browsers and NelmioCors do.
            if (in_array($request->headers->get('Origin'), [null, ''], true)) {
                return null;
            }

            $response->headers->set('Access-Control-Allow-Origin', '*');

            return '*';
        }

        $vary = $response->getVary();

        if (!in_array('Origin', $vary, true)) {
            $vary[] = 'Origin';
            $response->setVary($vary);
        }

        $origin = $request->headers->get('Origin');

        if ($origin === null || !in_array($origin, $cors->origins, true)) {
            return null;
        }

        $response->headers->set('Access-Control-Allow-Origin', $origin);

        return $origin;
    }
}
