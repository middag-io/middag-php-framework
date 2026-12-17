<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Support\Routing;

use Middag\Framework\Http\HttpKernelFactory;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Makes the kernel's URL matcher synthetic, so a test can put another matcher
 * in its place after the container is compiled. `HttpKernelFactory` registers
 * the matcher itself, after a host's `configure()` has run, so a definition
 * cannot be swapped before the build; a pass runs late enough.
 *
 * @internal
 */
final class SyntheticUrlMatcherPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $container->getDefinition(HttpKernelFactory::URL_MATCHER_ID)
            ->setSynthetic(true)
            ->setArguments([]);
    }
}
