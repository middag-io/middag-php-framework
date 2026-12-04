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
use Middag\Framework\Http\Response\CorsHeaderApplier;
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
 * {@see self::onResponse()} (`kernel.response`, priority 0) adds the policy's
 * headers (and `Vary: Origin`) to the actual response, an error response built
 * from an exception included (401, 422, 500). It only adds `Access-Control-*`
 * and `Vary`, so it does not depend on the order against `Response::prepare()`.
 *
 * @api
 */
final readonly class CorsListener
{
    /**
     * @param null|ContainerInterface $controllers where a `_controller` that is a service id and not a class is fetched
     */
    public function __construct(
        private RouteCollection $routes,
        private RequestContext $context,
        private ?ContainerInterface $controllers = null,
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
        CorsHeaderApplier::applyPreflight($cors, $requested, $request, $response);

        $event->setResponse($response);
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, method: 'onResponse', priority: 0)]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $target = $this->target($request->attributes->get('_controller'));

        if (null === $target) {
            return;
        }

        CorsHeaderApplier::apply($target[0], $target[1], $request, $event->getResponse());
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

        $target = $this->target($parameters['_controller'] ?? null);

        return null === $target ? null : CorsHeaderApplier::resolve($target[0], $target[1]);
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
     * `_controller`, without running it. A class is reflected by name; only a
     * service id that is not a class is fetched from the container.
     *
     * @return null|array{0: object|string, 1: string}
     */
    private function target(mixed $controller): ?array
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
            if (!$this->controllers instanceof ContainerInterface || !$this->controllers->has($class)) {
                return null;
            }

            $class = $this->controllers->get($class);
        }

        return is_object($class) || is_string($class) ? [$class, $method] : null;
    }
}
