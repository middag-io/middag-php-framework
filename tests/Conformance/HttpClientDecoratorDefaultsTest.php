<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Closure;
use Middag\Framework\Http\Client\Conformance\HttpClientDecoratorConformanceTestCase;
use Middag\Framework\Http\Client\DefaultDestinationGuard;
use Middag\Framework\Http\Client\GuardedHttpClient;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The HTTP decorator conformance kit run against the framework's own decorator
 * with the standalone guard.
 *
 * The standalone composition ignores the proxy variables of the environment
 * (proven by real HTTP in HttpClientSsrfTest); a proxy given as an option is
 * supported, so the proxy clause of the kit runs here too.
 *
 * @internal
 */
#[CoversNothing]
final class HttpClientDecoratorDefaultsTest extends HttpClientDecoratorConformanceTestCase
{
    protected function createDecoratedClient(HttpClientInterface $inner, Closure $resolve): HttpClientInterface
    {
        return new GuardedHttpClient($inner, new DefaultDestinationGuard($resolve));
    }

    protected function createProxiedClient(HttpClientInterface $inner, Closure $resolve, string $proxyIp): HttpClientInterface
    {
        return (new GuardedHttpClient($inner, new DefaultDestinationGuard($resolve)))->withOptions(['proxy' => 'http://' . $proxyIp . ':3128']);
    }
}
