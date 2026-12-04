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
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Lets a test build the kernel without the access boot check, to exercise what
 * the gate does at runtime when a port is missing: the boot check refuses such
 * a container, so the runtime answer is reachable only without it. The harness
 * keeps the check by default; a test that needs the runtime path opts out
 * explicitly and says why.
 *
 * @internal
 */
final class AccessBootCheck
{
    private function __construct() {}

    public static function remove(ContainerBuilder $container): void
    {
        $config = $container->getCompilerPassConfig();

        $config->setBeforeOptimizationPasses(array_values(array_filter(
            $config->getBeforeOptimizationPasses(),
            static fn (CompilerPassInterface $pass): bool => !$pass instanceof AccessConfigurationPass,
        )));
    }
}
