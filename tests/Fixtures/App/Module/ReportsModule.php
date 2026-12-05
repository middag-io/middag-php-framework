<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\App\Module;

use Middag\Framework\Kernel\Module\AbstractModule;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;

/**
 * A module of the example application: its controller is found by the one
 * discovery, and it adds an extension and a compiler pass.
 *
 * @internal
 */
final class ReportsModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'reports';

    public function getContainerExtension(): ExtensionInterface
    {
        return new ReportsExtension();
    }

    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new ReportsPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 50);
    }
}
