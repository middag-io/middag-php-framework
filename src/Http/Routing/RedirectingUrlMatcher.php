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

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Matcher\RedirectableUrlMatcher;

/**
 * The URL matcher the HTTP kernel uses: Symfony's {@see RedirectableUrlMatcher}
 * with the redirect Symfony's own full-stack matcher answers.
 *
 * Symfony's matcher decides when a GET or HEAD request deserves a redirect: the
 * path differs from a route only by its trailing slash, or the route requires
 * another scheme. It leaves {@see self::redirect()} abstract. FrameworkBundle
 * answers it with a controller that redirects with `permanent: true`, which is a
 * 301; so does this matcher, with a closure as `_controller` that returns
 * the absolute-URL redirect with {@see self::REDIRECT_STATUS}. The redirect
 * therefore goes through `kernel.controller` and `kernel.response` like any
 * action; the matched route's own controller, which Symfony's matcher merges
 * behind the redirect parameters, never runs.
 *
 * The URL is built from the request context: the request's own scheme (or the
 * scheme the route requires), its own host, its port when it is not the
 * scheme's default, the base URL, the matched path and the raw query string.
 * It is always absolute on the request's host, so a path such as `//other.host`
 * cannot send the client elsewhere.
 *
 * The kernel matches with {@see self::matchRequest()}, so a route condition
 * sees the `request` variable as in Symfony, next to `context` and `params`.
 *
 * @internal
 */
final class RedirectingUrlMatcher extends RedirectableUrlMatcher
{
    /**
     * Match-result key that holds the redirect URL. It never reaches a controller.
     */
    public const string REDIRECT_URL = '_middag_redirect_url';

    /**
     * The status of a trailing-slash or scheme redirect: what FrameworkBundle's
     * redirect controller answers for a `permanent: true` redirect.
     */
    public const int REDIRECT_STATUS = Response::HTTP_MOVED_PERMANENTLY;

    /**
     * Match the request as Symfony's matcher does, with the request exposed to
     * route conditions as `request`.
     *
     * Symfony re-derives a copy of the context from the request before
     * matching. The router listener has already synced this shared context from
     * the same request, so the context is used as is.
     *
     * @return array<string, mixed>
     */
    public function matchRequest(Request $request): array
    {
        $this->request = $request;

        try {
            $parameters = $this->match($request->getPathInfo());

            // Symfony merges the matched route's own parameters behind the
            // redirect's: a redirect keeps only its own, so the route's
            // controller, middleware defaults and values play no part in it.
            return isset($parameters[self::REDIRECT_URL])
                ? array_intersect_key($parameters, array_flip(['_controller', self::REDIRECT_URL, '_route']))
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
        $context = $this->getContext();
        $scheme ??= $context->getScheme();

        $port = '';

        if ('http' === $scheme && 80 !== $context->getHttpPort()) {
            $port = ':' . $context->getHttpPort();
        } elseif ('https' === $scheme && 443 !== $context->getHttpsPort()) {
            $port = ':' . $context->getHttpsPort();
        }

        $query = $context->getQueryString();

        $url = $scheme . '://' . $context->getHost() . $port . $context->getBaseUrl() . $path . ('' !== $query ? '?' . $query : '');

        return [
            '_controller' => static fn (): RedirectResponse => new RedirectResponse($url, self::REDIRECT_STATUS),
            self::REDIRECT_URL => $url,
            '_route' => $route,
        ];
    }
}
