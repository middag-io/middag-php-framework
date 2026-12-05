<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Module\Fixture\Composition;

use Middag\Framework\Kernel\Module\AbstractModule;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;

/**
 * A module with an extension and a compiler pass.
 *
 * @internal
 */
final class ExtensionModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'extension';

    public function getContainerExtension(): ExtensionInterface
    {
        return new RecordingExtension();
    }

    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new MarkerPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 50);
    }
}
