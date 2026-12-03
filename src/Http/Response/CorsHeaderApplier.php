<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Response;

use Middag\Framework\Http\Attribute\Cors;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the per-route CORS policy declared by `#[Cors]` (method, then class).
 *
 * {@see self::apply()} shapes the actual-request response, success or error:
 * `Access-Control-Allow-Origin`, `Access-Control-Allow-Credentials` and
 * `Access-Control-Expose-Headers`. {@see self::applyPreflight()} shapes the
 * kernel's answer to a preflight on that route: `Access-Control-Allow-Origin`,
 * `Access-Control-Allow-Methods`, `Access-Control-Allow-Headers`,
 * `Access-Control-Allow-Credentials` and `Access-Control-Max-Age`.
 *
 * A wildcard origin list emits `Access-Control-Allow-Origin: *`; a specific list
 * echoes the request `Origin` only when it is on the list, never any other
 * origin, and always adds `Vary: Origin`. An origin outside the list gets no
 * CORS header at all, so the browser blocks the read.
 *
 * @internal
 */
final class CorsHeaderApplier
{
    public static function apply(object|string $controller, string $method, Request $request, Response $response): void
    {
        $cors = self::resolve($controller, $method);

        if (!$cors instanceof Cors) {
            return;
        }

        $allowOrigin = self::allowOrigin($cors, $request, $response);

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
    public static function applyPreflight(Cors $cors, string $requestedMethod, Request $request, Response $response): void
    {
        $methods = array_map(strtoupper(...), $cors->methods);

        if ($methods !== [] && !in_array($requestedMethod, $methods, true)) {
            return;
        }

        if (self::allowOrigin($cors, $request, $response) === null) {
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
     * The `#[Cors]` of an action: the method's, else the class's (the class's
     * only for an action answered by `__call`).
     */
    public static function resolve(object|string $controller, string $method): ?Cors
    {
        // An action answered by __call has no method to carry attributes.
        $attributes = method_exists($controller, $method)
            ? (new ReflectionMethod($controller, $method))->getAttributes(Cors::class)
            : [];

        if ($attributes === []) {
            $attributes = (new ReflectionClass($controller))->getAttributes(Cors::class);
        }

        return $attributes === [] ? null : $attributes[0]->newInstance();
    }

    /**
     * Set `Access-Control-Allow-Origin` and return its value, or null when the
     * origin is not allowed. A policy with specific origins makes the response
     * vary on `Origin` either way, so a cache never serves one origin's answer
     * to another.
     */
    private static function allowOrigin(Cors $cors, Request $request, Response $response): ?string
    {
        if (in_array('*', $cors->origins, true)) {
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
