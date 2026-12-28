<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\DependencyInjection;

use Middag\Framework\Bus\Console\ConsumeMessagesCommand;
use Middag\Framework\Bus\DeliveryPolicies;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\Command\FailedMessagesRemoveCommand;
use Symfony\Component\Messenger\Command\FailedMessagesRetryCommand;
use Symfony\Component\Messenger\Command\FailedMessagesShowCommand;
use Symfony\Component\Scheduler\Command\DebugCommand;

/**
 * The console commands of the standalone composition (FW-008, The worker; FW-025,
 * Console): `messenger:consume` (Symfony's, with `--stop-when-empty`), `messenger:failed:show`,
 * `messenger:failed:retry`, `messenger:failed:remove` and `debug:scheduler`, as
 * services tagged `console.command` with FrameworkBundle's ids and argument
 * shapes. The arguments `MessengerPass` fills at compile time (receiver names,
 * bus ids, the failure transport locator) are placeholders here, as they are in
 * FrameworkBundle. Nothing here builds a console application: FW-025's
 * `StandaloneApp::console()` collects the tag.
 *
 * {@see MessengerDefinitions::register()} calls {@see self::register()};
 * {@see MessengerConfigurator::configure()} calls {@see self::useFailureTransport()}.
 *
 * @api
 */
final class MessengerConsoleCommands
{
    public const string CONSUME = 'console.command.messenger_consume_messages';

    public const string FAILED_RETRY = 'console.command.messenger_failed_messages_retry';

    public const string FAILED_SHOW = 'console.command.messenger_failed_messages_show';

    public const string FAILED_REMOVE = 'console.command.messenger_failed_messages_remove';

    public const string DEBUG_SCHEDULER = 'console.command.scheduler_debug';

    private const string TAG = 'console.command';

    private const string NATIVE_PHP_SERIALIZER = 'messenger.transport.native_php_serializer';

    public static function register(ContainerBuilder $container): void
    {
        $logger = new Reference(LoggerInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE);
        $phpSerializer = new Reference(self::NATIVE_PHP_SERIALIZER, ContainerBuilder::NULL_ON_INVALID_REFERENCE);

        self::define($container, self::CONSUME, ConsumeMessagesCommand::class, [
            new Reference('messenger.routable_message_bus'),
            new Reference(MessengerDefinitions::RECEIVER_LOCATOR),
            new Reference(MessengerDefinitions::EVENT_DISPATCHER),
            $logger,
            [],
            new Reference(MessengerDefinitions::RESET_SERVICES_LISTENER, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
            [],
            new Reference('messenger.rate_limiter_locator', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
            null,
        ]);

        $consume = $container->getDefinition(self::CONSUME);

        if (is_a((string) $consume->getClass(), ConsumeMessagesCommand::class, true)) {
            $consume->addMethodCall('keepWithin', [new Reference(DeliveryPolicies::class, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE)]);
        }

        self::define($container, self::FAILED_RETRY, FailedMessagesRetryCommand::class, [
            null,
            null,
            new Reference('messenger.routable_message_bus'),
            new Reference(MessengerDefinitions::EVENT_DISPATCHER),
            $logger,
            $phpSerializer,
            null,
        ]);

        self::define($container, self::FAILED_SHOW, FailedMessagesShowCommand::class, [null, null, $phpSerializer]);
        self::define($container, self::FAILED_REMOVE, FailedMessagesRemoveCommand::class, [null, null, $phpSerializer]);

        self::define($container, self::DEBUG_SCHEDULER, DebugCommand::class, [
            new ServiceLocatorArgument(new TaggedIteratorArgument('scheduler.schedule_provider', 'name', needsIndexes: true)),
        ]);
    }

    /**
     * Names the global failure transport on the three `messenger:failed:*`
     * commands, as FrameworkBundle does; `MessengerPass` builds their locator.
     */
    public static function useFailureTransport(ContainerBuilder $container, ?string $name): void
    {
        foreach ([self::FAILED_RETRY, self::FAILED_SHOW, self::FAILED_REMOVE] as $id) {
            if ($container->hasDefinition($id)) {
                $container->getDefinition($id)->replaceArgument(0, $name);
            }
        }
    }

    /**
     * @param list<mixed> $arguments
     */
    private static function define(ContainerBuilder $container, string $id, string $class, array $arguments): void
    {
        if ($container->hasDefinition($id)) {
            return;
        }

        $container->setDefinition($id, (new Definition($class, $arguments))->addTag(self::TAG));
    }
}
