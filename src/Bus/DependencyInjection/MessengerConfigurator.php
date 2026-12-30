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

use LogicException;
use Middag\Framework\Bus\Attribute\Delivery;
use Middag\Framework\Bus\DeliveryPolicies;
use Middag\Framework\Bus\Transport\DoctrineStoredMessages;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Bus\Worker\ListedWaitsRetryStrategy;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Observability\Contract\ProfileCollectorInterface;
use Middag\Framework\Privacy\StoredMessagesPlace;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * What FrameworkBundle's `registerMessengerConfiguration()` does with the
 * `framework.messenger` config tree, as plain code (FW-008).
 *
 * Call it after {@see MessengerDefinitions::register()}. For every bus it
 * registers a `MessageBus` tagged `messenger.bus` and writes the middleware list
 * to the `<bus>.middleware` parameter that Symfony's `MessengerPass` consumes;
 * for every transport it registers `messenger.transport.<name>`, built by
 * `messenger.transport_factory`, tagged `messenger.receiver`, with one retry
 * strategy (`messenger.retry.multiplier_retry_strategy.<name>`); it fills the
 * senders locator, the retry strategy locator and the failure listener, and
 * (on 8.1) the serializer locator.
 *
 * The default middleware stack of a bus is FrameworkBundle's, in Symfony's
 * order, with the profiling middleware first when a
 * {@see ProfileCollectorInterface} is bound at compile time, which
 * {@see ProfilingMiddlewarePass} decides:
 *
 * 1. `middag_profiling`
 * 2. `add_default_stamps_middleware`
 * 3. `add_bus_name_stamp_middleware` (argument: the bus id)
 * 4. `reject_redelivered_message_middleware`
 * 5. `dispatch_after_current_bus`
 * 6. `decode_failed_message_middleware` (8.1 only)
 * 7. `failed_message_processing_middleware`
 * 8. `send_message`
 * 9. `handle_message`
 *
 * **Extension point for adapters.** An adapter adds a middleware by defining
 * `messenger.middleware.<id>` and inserting `['id' => '<id>']` into the
 * `messenger.bus.default.middleware` parameter (the `<bus>.middleware` of the
 * bus) between `failed_message_processing_middleware` and `send_message`, after
 * this method and before `MessengerPass` reads it. `BusOptions` has no
 * middleware hook.
 *
 * The configurator also records what {@see MessageRoutingPass} needs in the
 * parameters {@see self::TRANSPORTS_PARAMETER}, {@see self::FAILURE_PARAMETER}
 * and {@see self::ROUTING_PARAMETER}.
 *
 * @api
 */
final class MessengerConfigurator
{
    public const string DEFAULT_BUS = 'messenger.bus.default';

    /**
     * Internal: name => the transport's DSN, options, serializer, failure
     * transport and whether it is synchronous. A build parameter (leading
     * `.`): Symfony removes it before the container is dumped, so a DSN that
     * carries a credential is never readable at runtime. An adapter reads the
     * transports through {@see MessengerTopology::fromContainer()}.
     */
    public const string TRANSPORTS_PARAMETER = '.middag.messenger.transports';

    /**
     * Internal: true once the transports were recorded. Unlike the build
     * parameter it stays, so {@see MessengerTopology::fromContainer()} tells a
     * read made after the topology was removed from a builder that never
     * recorded one.
     */
    public const string RECORDED_PARAMETER = 'middag.messenger.topology_recorded';

    /** The global failure transport name, or null. */
    public const string FAILURE_PARAMETER = 'middag.messenger.failure_transport';

    /** The extra routes: class or `*` => list of transport names. */
    public const string ROUTING_PARAMETER = 'middag.messenger.routing';

    /**
     * @throws LogicException when the options name a transport, a bus or a class that does not exist, or define several buses with no default
     */
    public static function configure(ContainerBuilder $container, MessengerOptions $options): void
    {
        $buses = $options->buses !== [] ? $options->buses : [self::DEFAULT_BUS => new BusOptions()];
        $defaultBus = $options->defaultBus ?? (count($buses) === 1 ? array_key_first($buses) : null);

        if ($defaultBus === null) {
            throw new LogicException('Invalid Messenger configuration: with more than one bus, MessengerOptions::$defaultBus must name the default bus.');
        }

        if (!isset($buses[$defaultBus])) {
            throw new LogicException(sprintf('Invalid Messenger configuration: the default bus "%s" is not a configured bus.', $defaultBus));
        }

        self::registerBuses($container, $buses, $defaultBus);
        self::registerTransports($container, $options);
        self::registerDelivery($container, $options->delivery);
    }

    /**
     * @param array<string, BusOptions> $buses
     */
    private static function registerBuses(ContainerBuilder $container, array $buses, string $defaultBus): void
    {
        $decodeFailed = MessengerDefinitions::hasDecodeFailedMiddleware();

        foreach ($buses as $busId => $bus) {
            $middleware = [];
            $middleware[] = ['id' => 'add_default_stamps_middleware'];
            $middleware[] = ['id' => 'add_bus_name_stamp_middleware', 'arguments' => [$busId]];
            $middleware[] = ['id' => 'reject_redelivered_message_middleware'];
            $middleware[] = ['id' => 'dispatch_after_current_bus'];

            if ($decodeFailed) {
                $middleware[] = ['id' => 'decode_failed_message_middleware'];
            }

            $middleware[] = ['id' => 'failed_message_processing_middleware'];
            $middleware[] = ['id' => 'send_message', 'arguments' => [$bus->allowNoSenders]];

            // 8.1 passes the argument by key, because its constructor has the
            // clock as the third argument; 7.4 passes it by position.
            $middleware[] = [
                'id' => 'handle_message',
                'arguments' => $decodeFailed ? ['index_1' => $bus->allowNoHandlers] : [$bus->allowNoHandlers],
            ];

            $container->setParameter($busId . '.middleware', $middleware);

            $definition = $container->register($busId, MessageBus::class)
                ->addArgument([])
                ->addTag('messenger.bus');

            if ($busId === $defaultBus) {
                // A host outside the container reads the bus by this id; an alias cannot carry the tag.
                $definition->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
                $container->setAlias('messenger.default_bus', $busId);
                $container->setAlias(MessageBusInterface::class, $busId);
            } else {
                $container->registerAliasForArgument($busId, MessageBusInterface::class);
            }
        }
    }

    private static function registerTransports(ContainerBuilder $container, MessengerOptions $options): void
    {
        $transports = $options->transports;

        $failureTransports = [];

        if ($options->failureTransport !== null) {
            if (!isset($transports[$options->failureTransport])) {
                throw new LogicException(sprintf('Invalid Messenger configuration: the failure transport "%s" is not a valid transport.', $options->failureTransport));
            }

            $container->setAlias('messenger.failure_transports.default', 'messenger.transport.' . $options->failureTransport);
            $failureTransports[] = $options->failureTransport;
        }

        $failureTransportsByName = [];

        foreach ($transports as $name => $transport) {
            if ($transport->failureTransport !== null) {
                if (!isset($transports[$transport->failureTransport])) {
                    throw new LogicException(sprintf('Invalid Messenger configuration: the failure transport "%s" of transport "%s" is not a valid transport.', $transport->failureTransport, $name));
                }

                $failureTransports[] = $transport->failureTransport;
                $failureTransportsByName[$name] = $transport->failureTransport;
            } elseif ($options->failureTransport !== null) {
                $failureTransportsByName[$name] = $options->failureTransport;
            }
        }

        $senderAliases = [];
        $retryReferences = [];
        $serializerReferences = [];
        $metadata = [];

        foreach ($transports as $name => $transport) {
            $tags = [
                'alias' => $name,
                'is_failure_transport' => in_array($name, $failureTransports, true),
            ];
            $synchronous = str_starts_with($transport->dsn, 'sync://');

            if ($synchronous) {
                $tags['is_consumable'] = false;
            }

            $transportId = 'messenger.transport.' . $name;

            // An adapter that registered its own transport keeps its definition.
            if ($container->hasDefinition($transportId)) {
                $existing = $container->getDefinition($transportId);

                if (!$existing->hasTag('messenger.receiver')) {
                    $existing->addTag('messenger.receiver', $tags);
                }
            } else {
                $container->setDefinition(
                    $transportId,
                    (new Definition(TransportInterface::class))
                        ->setFactory([new Reference('messenger.transport_factory'), 'createTransport'])
                        ->setArguments([$transport->dsn, $transport->options + ['transport_name' => $name], new Reference($transport->serializer)])
                        ->addTag('messenger.receiver', $tags),
                );
            }

            $senderAliases[$name] = $transportId;
            $serializerReferences[$name] = new Reference($transport->serializer);
            $metadata[$name] = [
                'dsn' => $transport->dsn,
                'options' => $transport->options,
                'serializer' => $transport->serializer,
                'failure_transport' => $failureTransportsByName[$name] ?? null,
                'synchronous' => $synchronous,
            ];
            $retryReferences[$name] = self::registerRetryStrategy($container, $name, $transport, $tags['is_failure_transport']);
        }

        $senderReferences = [];

        foreach ($senderAliases as $alias => $transportId) {
            $senderReferences[$alias] = new Reference($transportId);
        }

        foreach ($senderAliases as $transportId) {
            $senderReferences[$transportId] = new Reference($transportId);
        }

        $map = self::routingMap($options->routing, $senderReferences);
        $sendersLocator = ServiceLocatorTagPass::register($container, $senderReferences);

        $container->getDefinition(MessengerDefinitions::SENDERS_LOCATOR)
            ->replaceArgument(0, $map)
            ->replaceArgument(1, $sendersLocator);
        $container->getDefinition(MessengerDefinitions::RETRY_LISTENER)
            ->replaceArgument(0, $sendersLocator);
        $container->getDefinition(MessengerDefinitions::RETRY_STRATEGY_LOCATOR)
            ->replaceArgument(0, $retryReferences);

        if (MessengerDefinitions::hasDecodeFailedMiddleware()) {
            $container->getDefinition(MessengerDefinitions::SERIALIZER_LOCATOR)
                ->replaceArgument(0, $serializerReferences);
        }

        if ($failureTransports !== []) {
            $failureReferences = array_map(
                static fn (string $failureName): Reference => $senderReferences[$failureName],
                $failureTransportsByName,
            );

            $container->getDefinition(MessengerDefinitions::FAILURE_LISTENER)
                ->replaceArgument(0, ServiceLocatorTagPass::register($container, $failureReferences))
                ->replaceArgument(2, $failureTransportsByName);

            $failsTo = [];

            foreach ($failureTransports as $failureName) {
                $failsTo[$failureName] = $failureTransportsByName[$failureName] ?? $failureName;
            }

            $container->getDefinition(MessengerDefinitions::FAILURE_KEEPER)
                ->replaceArgument(0, $sendersLocator)
                ->replaceArgument(2, $failsTo);
        } else {
            $container->removeDefinition(MessengerDefinitions::FAILURE_LISTENER);
            $container->removeDefinition(MessengerDefinitions::FAILURE_KEEPER);
        }

        self::registerStoredMessages($container, $transports, $senderReferences, array_values(array_unique($failureTransports)));
        $container->setParameter(self::TRANSPORTS_PARAMETER, $metadata);
        $container->setParameter(self::RECORDED_PARAMETER, true);
        $container->setParameter(self::FAILURE_PARAMETER, $options->failureTransport);
        MessengerConsoleCommands::useFailureTransport($container, $options->failureTransport);
        $container->setParameter(self::ROUTING_PARAMETER, $options->routing);
    }

    /**
     * The place of personal data of the `doctrine://` transports (FW-027). A DSN
     * that is a reference is known only when the application runs, so it counts.
     *
     * @param array<string, TransportOptions> $transports
     * @param array<string, Reference>        $references
     * @param list<string>                    $failures
     */
    private static function registerStoredMessages(ContainerBuilder $container, array $transports, array $references, array $failures): void
    {
        $doctrine = array_filter($transports, static fn (TransportOptions $transport): bool => str_starts_with($transport->dsn, DoctrineTransportFactory::SCHEME) || str_starts_with($transport->dsn, '%'));

        if ($doctrine === [] || !DoctrineTransportFactory::isAvailable()) {
            return;
        }

        $container->register(DoctrineStoredMessages::class, DoctrineStoredMessages::class)
            ->setArguments([new ServiceLocatorArgument(array_intersect_key($references, $doctrine)), $failures]);
        StoredMessagesPlace::register($container, new Reference(DoctrineStoredMessages::class));
    }

    /**
     * @param array<class-string, Delivery> $delivery
     */
    private static function registerDelivery(ContainerBuilder $container, array $delivery): void
    {
        $declared = [];

        foreach ($delivery as $type => $declaration) {
            if (!class_exists($type) && !interface_exists($type)) {
                throw new LogicException(sprintf('Invalid Messenger configuration: MessengerOptions::$delivery names "%s", which is not a class or an interface.', $type));
            }

            $declared[$type] = new Definition(Delivery::class, [$declaration->onLost, $declaration->deadlineSeconds]);
        }

        $container->getDefinition(DeliveryPolicies::class)->replaceArgument(0, $declared);
    }

    private static function registerRetryStrategy(ContainerBuilder $container, string $name, TransportOptions $transport, bool $keepsFailures): Reference
    {
        if (is_string($transport->retryStrategy)) {
            return new Reference($transport->retryStrategy);
        }

        $options = $transport->retryStrategy ?? [];
        $serviceId = sprintf('messenger.retry.multiplier_retry_strategy.%s', $name);

        if (!isset($options['delay']) && !isset($options['multiplier']) && !isset($options['max_delay'])) {
            // No wait of its own: the list of the framework, under the same id.
            // A failure transport keeps the first one: a delayed message is in
            // no list, and a person who repeats it looks for it again.
            $container->register($serviceId, ListedWaitsRetryStrategy::class)
                ->setArguments([
                    $keepsFailures ? [TransportOptions::RETRY_WAITS[0]] : TransportOptions::RETRY_WAITS,
                    $options['max_retries'] ?? TransportOptions::RETRY_DEFAULTS['max_retries'],
                    (float) ($options['jitter'] ?? TransportOptions::RETRY_WAITS_JITTER),
                ]);

            return new Reference($serviceId);
        }

        $retry = $options + TransportOptions::RETRY_DEFAULTS;
        $definition = new ChildDefinition(MessengerDefinitions::ABSTRACT_RETRY_STRATEGY);
        $definition
            ->replaceArgument(0, $retry['max_retries'])
            ->replaceArgument(1, $retry['delay'])
            ->replaceArgument(2, $retry['multiplier'])
            ->replaceArgument(3, $retry['max_delay'])
            ->replaceArgument(4, $retry['jitter']);
        $container->setDefinition($serviceId, $definition);

        return new Reference($serviceId);
    }

    /**
     * @param array<string, list<string>> $routing
     * @param array<string, Reference>    $senderReferences
     *
     * @return array<string, list<string>>
     */
    private static function routingMap(array $routing, array $senderReferences): array
    {
        $map = [];

        foreach ($routing as $message => $senders) {
            if ($message !== '*' && !class_exists($message) && !interface_exists($message, false) && preg_match('/^(?:[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*+\\\)++\*$/', $message) !== 1) {
                throw new LogicException(sprintf('Invalid Messenger routing configuration: class or interface "%s" not found.', $message));
            }

            foreach ($senders as $sender) {
                if (!isset($senderReferences[$sender])) {
                    throw new LogicException(sprintf('Invalid Messenger routing configuration: the "%s" class is being routed to a sender called "%s". This is not a valid transport.', $message, $sender));
                }
            }

            $map[$message] = $senders;
        }

        return $map;
    }
}
