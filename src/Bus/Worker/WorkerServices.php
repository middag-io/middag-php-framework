<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Worker;

use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Registers `middag.worker_factory` (FW-008, The worker). Guarded, so a host
 * that registered its own keeps it.
 *
 * Needs {@see MessengerDefinitions::register()} and
 * {@see MessengerConfigurator::configure()}
 * to have run: it reads `messenger.default_bus`, `event_dispatcher`,
 * `messenger.listener.reset_services` and `messenger.receiver_locator`.
 *
 * @api
 */
final class WorkerServices
{
    public const string FACTORY_ID = 'middag.worker_factory';

    public static function register(ContainerBuilder $container): void
    {
        if ($container->hasDefinition(self::FACTORY_ID)) {
            return;
        }

        $container->register(self::FACTORY_ID, WorkerFactory::class)
            ->addTag(HostVisibilityPass::HOST_ENTRY_TAG)
            ->setArguments([
                new Reference(MessengerDefinitions::EVENT_DISPATCHER),
                new Reference('messenger.default_bus'),
                new Reference(MessengerDefinitions::RESET_SERVICES_LISTENER, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                new Reference(MessengerDefinitions::RECEIVER_LOCATOR),
                new Reference(LoggerInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
            ]);
    }
}
