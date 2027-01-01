<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\CapabilityApp\Module\Source;

use Middag\Framework\Http\Contract\CapabilitySourceInterface;
use Middag\Framework\Kernel\Module\AbstractModule;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A module that brings the source of the capabilities.
 *
 * @internal
 */
final class SourceModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'source';

    public function build(ContainerBuilder $container): void
    {
        $container->register(CapabilitySourceInterface::class, MemorySource::class);
    }
}
