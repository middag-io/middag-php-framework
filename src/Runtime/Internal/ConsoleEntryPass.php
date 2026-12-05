<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime\Internal;

use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Marks the console command loader, which Symfony's `AddConsoleCommandPass`
 * creates, as a host entry, so the composition reads it by id and
 * {@see HostVisibilityPass} stays the only pass that publishes a service.
 *
 * @internal
 */
final class ConsoleEntryPass implements CompilerPassInterface
{
    public const string COMMAND_LOADER = 'console.command_loader';

    public function process(ContainerBuilder $container): void
    {
        if ($container->hasDefinition(self::COMMAND_LOADER)) {
            $container->getDefinition(self::COMMAND_LOADER)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        }
    }
}
