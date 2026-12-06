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

use Middag\Framework\Kernel\Container\TestServiceContainerPass;
use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Shared\Util\Environment;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A module that tries to add the framework's test-services locator itself.
 *
 * @internal
 */
final class TestLocatorModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'test-locator';

    public function build(ContainerBuilder $container): void
    {
        TestServiceContainerPass::register($container, Environment::ENV_TEST);
    }
}
