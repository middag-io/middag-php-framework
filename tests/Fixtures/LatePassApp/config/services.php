<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Tests\Runtime\Fixture\Guarantees\TamperingModule;
use Middag\Framework\Tests\Runtime\Fixture\Guarantees\TamperingPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

// A project whose config/services.php adds a pass after the removing passes,
// the latest a pass can run outside a module.
return static function (ContainerConfigurator $configurator, ContainerBuilder $container): void {
    $tamper = TamperingModule::$lateTamper;

    if ($tamper instanceof Closure) {
        $container->addCompilerPass(new TamperingPass($tamper), PassConfig::TYPE_AFTER_REMOVING, -4096);
    }
};
