<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Fixture;

use Middag\Framework\Kernel\Contract\ServiceLoaderInterface;
use Middag\Framework\Kernel\ServiceDiscovery;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The open-source reference implementation of {@see ServiceLoaderInterface}:
 * a loader over {@see ServiceDiscovery}, the package's own discovery engine,
 * holding the container it registers into and the resource it scans.
 *
 * A host discovery loader does the same over the host's own layout, which is
 * why the conformance kit asks for the loader and not for the engine. Facades
 * are not services: a host hands the list `ServiceDiscovery::register()`
 * returns to `KernelPasses::register()`; this reference project has none.
 *
 * @internal
 */
final readonly class DiscoveryServiceLoader implements ServiceLoaderInterface
{
    public function __construct(
        private ContainerBuilder $container,
        private string $projectRoot,
        private string $namespace,
        private string $sourceDirectory,
    ) {}

    public function load(): void
    {
        ServiceDiscovery::register(
            $this->container,
            $this->projectRoot,
            $this->namespace,
            ServiceDiscovery::DEFAULT_EXCLUDE,
            $this->sourceDirectory,
        );
    }
}
