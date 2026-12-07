<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Inertia\Support;

use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;

/**
 * A request as a host routes it: the kernel matches the route's path, while
 * the request URI is the URL the browser is on (an admin page with the route
 * in its query, a plugin entry script).
 *
 * @internal
 */
final class HostRoutedRequest
{
    private function __construct() {}

    /**
     * @param array<string, string> $server
     */
    public static function create(string $routePath, string $browserUri, array $server = []): Request
    {
        $request = Request::create($routePath, 'GET', server: $server);
        // Fix the routed path first, then give the request the browser's URI.
        $request->getPathInfo();
        $request->server->set('REQUEST_URI', $browserUri);
        (new ReflectionProperty(Request::class, 'requestUri'))->setValue($request, $browserUri);

        return $request;
    }
}
