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
use Middag\Framework\Cache\Conformance\CacheAdapterConformanceTestCase;
use Middag\Framework\Tests\Cache\Support\RemotePool;
use Middag\Framework\Tests\Cache\Support\RemoteStore;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Cache\Adapter\AdapterInterface;

/**
 * The cache adapter conformance kit run against a backend that can go down,
 * which the filesystem adapter of the default does not do.
 *
 * It covers nothing: the pool is a fixture of the suite.
 *
 * @internal
 */
#[CoversNothing]
final class CacheAdapterOfAServerTest extends CacheAdapterConformanceTestCase
{
    private RemoteStore $store;

    protected function setUp(): void
    {
        $this->store = new RemoteStore();
    }

    protected function createAdapter(): AdapterInterface
    {
        return new RemotePool($this->store);
    }

    protected function breakBackend(): Closure
    {
        $this->store->up = false;

        return function (): void {
            $this->store->up = true;
        };
    }
}
