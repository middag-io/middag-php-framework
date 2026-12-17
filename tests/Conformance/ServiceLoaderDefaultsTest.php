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

use Middag\Framework\Kernel\Conformance\ServiceLoaderConformanceTestCase;
use Middag\Framework\Kernel\Contract\ServiceLoaderInterface;
use Middag\Framework\Tests\Conformance\Fixture\DiscoveryServiceLoader;
use Middag\Framework\Tests\Conformance\Fixture\ServiceLoaderProject\Catalog\Clock;
use Middag\Framework\Tests\Conformance\Fixture\ServiceLoaderProject\Catalog\Greeter;
use Middag\Framework\Tests\Conformance\Fixture\ServiceLoaderProject\Outside\Untouched;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The service loader kit run against the open-source reference loader, which
 * discovers a small project through `ServiceDiscovery`, the engine a host
 * loader uses as well. The proprietary core's host loader extends the same kit
 * in its own suite.
 *
 * @internal
 */
#[CoversClass(ServiceLoaderConformanceTestCase::class)]
final class ServiceLoaderDefaultsTest extends ServiceLoaderConformanceTestCase
{
    protected function createLoader(ContainerBuilder $container): ServiceLoaderInterface
    {
        return new DiscoveryServiceLoader(
            $container,
            __DIR__ . '/Fixture/ServiceLoaderProject',
            'Middag\Framework\Tests\Conformance\Fixture\ServiceLoaderProject\Catalog',
            'Catalog',
        );
    }

    protected function serviceClass(): string
    {
        return Greeter::class;
    }

    protected function dependencyClass(): string
    {
        return Clock::class;
    }

    protected function classOutsideTheLoader(): string
    {
        return Untouched::class;
    }
}
