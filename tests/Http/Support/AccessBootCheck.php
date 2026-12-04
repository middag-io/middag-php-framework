<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Support;

use Middag\Framework\Http\DependencyInjection\AccessConfigurationPass;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Lets a test build the kernel without the access boot check, to exercise what
 * the gate does at runtime when a port is missing: the boot check refuses such
 * a container, so the runtime answer is reachable only without it. The
 * pass keeps its priority: only its entry is removed.
 *
 * @internal
 */
final class AccessBootCheck
{
    private function __construct() {}

    public static function remove(ContainerBuilder $container): void
    {
        $config = $container->getCompilerPassConfig();
        $property = new ReflectionProperty(PassConfig::class, 'beforeOptimizationPasses');
        $passes = $property->getValue($config);

        foreach ($passes as $priority => $list) {
            foreach ($list as $index => $pass) {
                if ($pass instanceof AccessConfigurationPass) {
                    unset($passes[$priority][$index]);
                }
            }
        }

        $property->setValue($config, $passes);
    }
}
