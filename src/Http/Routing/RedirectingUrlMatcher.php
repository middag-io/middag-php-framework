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

use Middag\Framework\Http\HttpKernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Matcher\RedirectableUrlMatcher;

/**
 * The URL matcher the HTTP kernel uses: Symfony's {@see RedirectableUrlMatcher}
 * with the redirect target the full-stack framework would build.
 *
 * Symfony's matcher decides when a GET or HEAD request deserves a redirect: the
 * path differs from a route only by its trailing slash, or the route requires
 * another scheme. It leaves {@see self::redirect()} abstract; the full-stack
 * framework answers it with a controller that builds the URL. This kernel has no
 * such controller, so the match result carries the absolute URL under
 * {@see self::REDIRECT_URL} and {@see HttpKernel} answers it with a 301 before
 * any controller, middleware or auth runs.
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
     * Match the request as Symfony's matcher does, with the request exposed to
     * route conditions as `request`.
     *
     * Symfony re-derives a copy of the context from the request before
     * matching. The kernel has already synced this context from the same
     * request and then applied its explicit base path, so the context is used
     * as is: re-deriving it would drop that base path from the `context`
     * condition variable and from redirect URLs.
     *
     * @return array<string, mixed>
     */
    public function matchRequest(Request $request): array
    {
        $this->request = $request;

        try {
            return $this->match($request->getPathInfo());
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

        return [
            self::REDIRECT_URL => $scheme . '://' . $context->getHost() . $port . $context->getBaseUrl() . $path . ('' !== $query ? '?' . $query : ''),
            '_route' => $route,
        ];
    }
}
