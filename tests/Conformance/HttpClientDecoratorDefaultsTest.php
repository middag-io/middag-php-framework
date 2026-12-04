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
 * The standalone composition has no proxy: it ignores the proxy variables of
 * the environment (proven by real HTTP in HttpClientSsrfTest), so the proxy
 * clause of the kit is the host's and is skipped here.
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
}
