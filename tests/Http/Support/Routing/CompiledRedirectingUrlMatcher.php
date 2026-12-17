<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Support\Routing;

use Middag\Framework\Http\Routing\RedirectingUrlMatcher;
use Middag\Framework\Tests\Http\KernelRouteSourceContractTest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\Matcher\RedirectableUrlMatcherInterface;
use Symfony\Component\Routing\RouteCollection;

/**
 * What a cached matcher would look like: Symfony's {@see CompiledUrlMatcher}
 * over the array {@see CompiledUrlMatcherDumper}
 * produces from the warm-up `RouteCollection`, with the framework's redirect
 * and request semantics.
 *
 * This is a test double, not a cache: the route-source contract says a MINOR
 * of `2.x` may compile and cache the matcher, and this class is what holds
 * that promise to the regression cases. Implementing the cache is out of the
 * scope of 2.0.0 (middag-io/middag-php-framework#281).
 *
 * The redirect is not reimplemented here. It is delegated to the kernel's own
 * {@see RedirectingUrlMatcher}, which is `final`, so the comparison in
 * {@see KernelRouteSourceContractTest} answers
 * with the framework's redirect and not with a second copy of it that could
 * drift.
 *
 * @internal
 */
final class CompiledRedirectingUrlMatcher extends CompiledUrlMatcher implements RedirectableUrlMatcherInterface
{
    /**
     * Match the request as {@see RedirectingUrlMatcher::matchRequest()} does:
     * the request is exposed to route conditions, and a redirect keeps only
     * its own parameters.
     *
     * @return array<string, mixed>
     */
    public function matchRequest(Request $request): array
    {
        $this->request = $request;

        try {
            $parameters = $this->match($request->getPathInfo());

            return isset($parameters[RedirectingUrlMatcher::REDIRECT_URL])
                ? array_intersect_key($parameters, array_flip(['_controller', RedirectingUrlMatcher::REDIRECT_URL, '_route']))
                : $parameters;
        } finally {
            $this->request = null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function redirect(string $path, string $route, ?string $scheme = null): array
    {
        // Built over an empty collection: redirect() reads only the context.
        return (new RedirectingUrlMatcher(new RouteCollection(), $this->getContext()))
            ->redirect($path, $route, $scheme);
    }
}
