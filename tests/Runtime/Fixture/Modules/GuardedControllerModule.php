<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime\Fixture\Modules;

use Middag\Framework\Kernel\Container\ControllerLocatorPass;
use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Tests\Http\Fixture\RoutedGuardedController;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A module whose pass at priority 11 tags a controller that declares login
 * and a capability.
 *
 * @internal
 */
final class GuardedControllerModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'guarded';

    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $container->register(RoutedGuardedController::class, RoutedGuardedController::class)->addTag(ControllerLocatorPass::TAG);
            }
        }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 11);
    }
}
