<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\ComposedApp\Module;

use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Observability\Contract\ProfileCollectorInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Binds a profile collector in build(), after the composition configured the bus.
 *
 * @internal
 */
final class ProfilingModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'profiling';

    public function build(ContainerBuilder $container): void
    {
        $container->register(ProfileCollectorInterface::class, RecordingProfileCollector::class);
    }
}
