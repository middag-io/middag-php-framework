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

use Doctrine\DBAL\Connection as DbalConnection;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Contract\DeliveryTimeInterface;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Bus\DeliveryPolicies;
use Middag\Framework\Bus\Middleware\ProfilingMiddleware;
use Middag\Framework\Bus\Middleware\RejectLostDeliveryMiddleware;
use Middag\Framework\Bus\Middleware\UserContextFrame;
use Middag\Framework\Bus\Middleware\UserContextFrameMiddleware;
use Middag\Framework\Bus\Middleware\UserContextMiddleware;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Bus\Worker\DeliveryListener;
use Middag\Framework\Bus\Worker\FailedMessageKeeper;
use Middag\Framework\Bus\Worker\FailedWork;
use Middag\Framework\Bus\Worker\FailureDetailsListener;
use Middag\Framework\Bus\Worker\FailureLogger;
use Middag\Framework\Bus\Worker\RequestIdListener;
use Middag\Framework\Bus\Worker\WorkerDeliveryTime;
use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\WorkInHand;
use Middag\Framework\Observability\Contract\ProfileCollectorInterface;
use Middag\Framework\Observability\RequestId;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface as SymfonyClockInterface;
use Symfony\Component\DependencyInjection\Argument\AbstractArgument;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpKernel\DependencyInjection\ResettableServicePass;
use Symfony\Component\HttpKernel\DependencyInjection\ServicesResetter;
use Symfony\Component\Messenger\EventListener\ResetMemoryUsageListener;
use Symfony\Component\Messenger\EventListener\ResetServicesListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnCustomStopExceptionListener;
use Symfony\Component\Messenger\Handler\RedispatchMessageHandler;
use Symfony\Component\Messenger\Middleware\AddBusNameStampMiddleware;
use Symfony\Component\Messenger\Middleware\AddDefaultStampsMiddleware;
use Symfony\Component\Messenger\Middleware\DispatchAfterCurrentBusMiddleware;
use Symfony\Component\Messenger\Middleware\FailedMessageProcessingMiddleware;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Middleware\ValidationMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransportFactory;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\Sync\SyncTransportFactory;
use Symfony\Component\Messenger\Transport\TransportFactory;
use Symfony\Component\Scheduler\EventListener\DispatchSchedulerEventListener;
use Symfony\Component\Scheduler\Messenger\SchedulerTransportFactory;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessageHandler;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The fixed part of FrameworkBundle's `messenger.php` (and the three services of
 * its `scheduler.php`), registered on any `ContainerBuilder` with FrameworkBundle's
 * service ids, so documentation, tooling and the console commands apply as they
 * are (FW-008).
 *
 * It registers the middleware (abstract when they take arguments), the senders
 * and receiver locators, the retry strategy locator and the abstract strategy,
 * the retry, failure, stop-exception and memory-reset listeners, the transport factories, the routable bus,
 * the redispatch handler and the services resetter, then calls
 * {@see MessengerAutoconfiguration::register()}. The part that depends on the
 * configuration (buses, transports, routes) is
 * {@see MessengerConfigurator::configure()}.
 *
 * Not defined: the AMQP, Redis, SQS and Beanstalkd factories (a component with the
 * bridge installs it, and the autoconfiguration tags its factory),
 * `PhpSerializer`, the signing serializer, the lock-based deduplication
 * middleware and its listeners, and the `traceable` middleware.
 *
 * The scheduler transport factory needs `Symfony\Component\Clock\ClockInterface`
 * bound; `FrameworkDefaults` binds it, a host that builds its own builder binds
 * its own.
 *
 * On Symfony 8.1 the definitions also carry `DecodeFailedMessageMiddleware` with
 * `messenger.transport.serializer_locator`, and `HandleMessageMiddleware` takes
 * the clock; on 7.4 neither exists.
 *
 * @api
 */
final class MessengerDefinitions
{
    public const string SENDERS_LOCATOR = 'messenger.senders_locator';

    public const string RECEIVER_LOCATOR = 'messenger.receiver_locator';

    public const string RETRY_STRATEGY_LOCATOR = 'messenger.retry_strategy_locator';

    public const string ABSTRACT_RETRY_STRATEGY = 'messenger.retry.abstract_multiplier_retry_strategy';

    public const string SERIALIZER_LOCATOR = 'messenger.transport.serializer_locator';

    public const string DEFAULT_SERIALIZER = 'messenger.default_serializer';

    public const string RETRY_LISTENER = 'messenger.retry.send_failed_message_for_retry_listener';

    public const string FAILURE_LISTENER = 'messenger.failure.send_failed_message_to_failure_transport_listener';

    /** @internal */
    public const string FAILURE_KEEPER = 'middag.bus.failed_message_keeper';

    public const string RESET_SERVICES_LISTENER = 'messenger.listener.reset_services';

    public const string STOP_EXCEPTION_LISTENER = 'messenger.listener.stop_worker_on_stop_exception_listener';

    public const string RESET_MEMORY_LISTENER = 'messenger.listener.reset_memory_usage';

    public const string SERVICES_RESETTER = 'services_resetter';

    public const string EVENT_DISPATCHER = 'event_dispatcher';

    private const string SUBSCRIBER_TAG = 'kernel.event_subscriber';

    /** The class of the services resetter of the installed Symfony line, or null when the line has none. */
    public static function servicesResetterClass(): ?string
    {
        foreach ([
            'Symfony\Component\DependencyInjection\ServicesResetter',
            ServicesResetter::class,
        ] as $class) {
            if (class_exists($class)) {
                return $class;
            }
        }

        return null;
    }

    /**
     * The `ResettableServicePass` of the installed line (8.1: dependency-injection; 7.4: http-kernel), or null when the line has none.
     *
     * @return null|class-string<CompilerPassInterface>
     */
    public static function resettableServicePassClass(): ?string
    {
        foreach ([
            'Symfony\Component\DependencyInjection\Compiler\ResettableServicePass',
            ResettableServicePass::class,
        ] as $class) {
            if (is_subclass_of($class, CompilerPassInterface::class)) {
                return $class;
            }
        }

        return null;
    }

    /** Symfony 8.1 adds `DecodeFailedMessageMiddleware`; 7.4 has no such class. */
    public static function hasDecodeFailedMiddleware(): bool
    {
        // A variable, not a ::class constant: the class exists on 8.1 only.
        $class = 'Symfony\Component\Messenger\Middleware\DecodeFailedMessageMiddleware';

        return class_exists($class);
    }

    public static function register(ContainerBuilder $container): void
    {
        self::registerMiddleware($container);
        self::registerLocators($container);
        self::registerTransportFactories($container);
        self::registerListeners($container);
        self::registerRoutableBus($container);
        self::registerScheduler($container);
        MessengerConsoleCommands::register($container);
        self::registerResetter($container);

        MessengerAutoconfiguration::register($container);
    }

    private static function registerMiddleware(ContainerBuilder $container): void
    {
        $logger = new Reference(LoggerInterface::class, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE);

        $container->register('messenger.middleware.send_message', SendMessageMiddleware::class)
            ->setAbstract(true)
            ->setArguments([new Reference(self::SENDERS_LOCATOR), new Reference(self::EVENT_DISPATCHER)])
            ->addMethodCall('setLogger', [$logger]);

        // 8.1 puts allowNoHandlers at index 1 and the clock at index 2; 7.4 has
        // the handlers locator only, so the bus appends allowNoHandlers.
        $handleArguments = [new AbstractArgument('bus handler resolver')];

        if (self::hasDecodeFailedMiddleware()) {
            $handleArguments[] = false;
            $handleArguments[] = new Reference(SymfonyClockInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE);
        }

        $container->register('messenger.middleware.handle_message', HandleMessageMiddleware::class)
            ->setAbstract(true)
            ->setArguments($handleArguments)
            ->addMethodCall('setLogger', [$logger]);

        $container->register('messenger.middleware.add_default_stamps_middleware', AddDefaultStampsMiddleware::class);
        $container->register('messenger.middleware.add_bus_name_stamp_middleware', AddBusNameStampMiddleware::class)
            ->setAbstract(true);
        $container->register('messenger.middleware.dispatch_after_current_bus', DispatchAfterCurrentBusMiddleware::class);
        $container->register('messenger.middleware.validation', ValidationMiddleware::class)
            ->setArguments([new Reference(ValidatorInterface::class)]);
        $container->register('messenger.middleware.reject_redelivered_message_middleware', RejectLostDeliveryMiddleware::class)
            ->setArguments([new Reference(DeliveryPolicies::class), new Reference(SymfonyClockInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE)]);
        $container->register('messenger.middleware.failed_message_processing_middleware', FailedMessageProcessingMiddleware::class);

        if (self::hasDecodeFailedMiddleware()) {
            $container->register(self::SERIALIZER_LOCATOR, ServiceLocator::class)
                ->setArguments([[]])
                ->addTag('container.service_locator');
            $container->register('messenger.middleware.decode_failed_message_middleware', 'Symfony\Component\Messenger\Middleware\DecodeFailedMessageMiddleware')
                ->setArguments([new Reference(self::SERIALIZER_LOCATOR)]);
        }

        // The framework's own: records the message class and the handling duration.
        $container->register('messenger.middleware.middag_profiling', ProfilingMiddleware::class)
            ->setArguments([new Reference(ProfileCollectorInterface::class)]);

        // The framework's own: stamps the user context on the sending side.
        // UserContextMiddlewarePass puts it on the buses or removes it.
        $container->register(UserContextMiddlewarePass::FRAME_ID, UserContextFrame::class);
        // The resolver is a closure: a received envelope never builds it.
        $container->register(UserContextMiddlewarePass::MIDDLEWARE_ID, UserContextMiddleware::class)
            ->setArguments([
                new ServiceClosureArgument(new Reference(UserContextResolverInterface::class)),
                new Reference(self::SENDERS_LOCATOR),
                new Reference(UserContextMiddlewarePass::FRAME_ID),
            ]);
        $container->register(UserContextMiddlewarePass::FRAME_MIDDLEWARE_ID, UserContextFrameMiddleware::class)
            ->setArguments([new Reference(UserContextMiddlewarePass::FRAME_ID)]);
    }

    private static function registerLocators(ContainerBuilder $container): void
    {
        $container->register(self::SENDERS_LOCATOR, SendersLocator::class)
            ->setArguments([
                new AbstractArgument('per message senders map'),
                new AbstractArgument('senders service locator'),
            ]);

        $container->register(self::RECEIVER_LOCATOR, ServiceLocator::class)
            ->setArguments([[]])
            ->addTag('container.service_locator');

        $container->register(self::RETRY_STRATEGY_LOCATOR, ServiceLocator::class)
            ->setArguments([[]])
            ->addTag('container.service_locator');

        $container->register(self::ABSTRACT_RETRY_STRATEGY, MultiplierRetryStrategy::class)
            ->setAbstract(true)
            ->setArguments([
                new AbstractArgument('max retries'),
                new AbstractArgument('delay ms'),
                new AbstractArgument('multiplier'),
                new AbstractArgument('max delay ms'),
                new AbstractArgument('jitter'),
            ]);

        // The serializer of every transport (FW-008, Serialization): a queue row
        // never chooses a class or carries an arbitrary stamp.
        $container->register(CommandSerializer::class, CommandSerializer::class);
        $container->setAlias(self::DEFAULT_SERIALIZER, CommandSerializer::class);
    }

    private static function registerTransportFactories(ContainerBuilder $container): void
    {
        $container->register('messenger.transport_factory', TransportFactory::class)
            ->setArguments([new TaggedIteratorArgument(MessengerAutoconfiguration::TRANSPORT_FACTORY_TAG)]);

        $container->register('messenger.transport.sync.factory', SyncTransportFactory::class)
            ->setArguments([new Reference('messenger.routable_message_bus')])
            ->addTag(MessengerAutoconfiguration::TRANSPORT_FACTORY_TAG);

        $container->register('messenger.transport.in_memory.factory', InMemoryTransportFactory::class)
            ->setArguments([new Reference(SymfonyClockInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE)])
            ->addTag(MessengerAutoconfiguration::TRANSPORT_FACTORY_TAG)
            ->addTag('kernel.reset', ['method' => 'reset']);

        // The `doctrine://` factory over the container's single DBAL connection,
        // only when the packages are installed.
        if (DoctrineTransportFactory::isAvailable()) {
            $container->register('messenger.transport.doctrine.factory', DoctrineTransportFactory::class)
                ->setArguments([new Reference(DbalConnection::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE)])
                ->addTag(MessengerAutoconfiguration::TRANSPORT_FACTORY_TAG);
        }
    }

    private static function registerListeners(ContainerBuilder $container): void
    {
        $logger = new Reference(LoggerInterface::class, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE);
        $redactor = new Reference(SecretRedactorInterface::class, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE);

        $container->register(self::RETRY_LISTENER, SendFailedMessageForRetryListener::class)
            ->setArguments([
                new AbstractArgument('senders service locator'),
                new Reference(self::RETRY_STRATEGY_LOCATOR),
                new Definition(FailureLogger::class, [$logger, $redactor]),
                new Reference(self::EVENT_DISPATCHER),
            ])
            ->addTag(self::SUBSCRIBER_TAG);

        $container->register('messenger.failure.add_error_details_stamp_listener', FailureDetailsListener::class)
            ->setArguments([$logger, $redactor])
            ->addTag(self::SUBSCRIBER_TAG);

        // The framework's own: when the total time of a message starts, and the
        // notice about a type that repeats without having declared it.
        // MessengerConfigurator fills what the application declares.
        $container->register(DeliveryPolicies::class, DeliveryPolicies::class)
            ->setArguments([[]]);
        $container->register('middag.bus.delivery_listener', DeliveryListener::class)
            ->setArguments([new Reference(DeliveryPolicies::class), $logger, new Reference(SymfonyClockInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE)])
            ->addTag(self::SUBSCRIBER_TAG);

        // The framework's own: the id of the request goes with the message.
        if (!$container->has(RequestId::class)) {
            $container->register(RequestId::class, RequestId::class);
        }

        if (!$container->has(WorkInHand::class)) {
            $container->register(WorkInHand::class, WorkInHand::class);
        }

        $container->register('middag.bus.request_id_listener', RequestIdListener::class)
            ->setArguments([new Reference(RequestId::class), new Reference(WorkInHand::class)])
            ->addTag(self::SUBSCRIBER_TAG);

        // The framework's own: the lines of a failure say who acted.
        $container->register(FailedWork::class, FailedWork::class)
            ->addTag(self::SUBSCRIBER_TAG);

        // The framework's own: more time for the message in hand.
        $container->register(DeliveryTimeInterface::class, WorkerDeliveryTime::class)
            ->setArguments([$logger, new Reference(self::RECEIVER_LOCATOR)])
            ->addTag(self::SUBSCRIBER_TAG);

        $container->register(self::FAILURE_LISTENER, SendFailedMessageToFailureTransportListener::class)
            ->setArguments([
                new AbstractArgument('failure transports'),
                new Definition(FailureLogger::class, [$logger, $redactor]),
                new AbstractArgument('failure transports by name'),
            ])
            ->addTag(self::SUBSCRIBER_TAG);

        // The framework's own: what is repeated and fails stays in the failure transport.
        $container->register(self::FAILURE_KEEPER, FailedMessageKeeper::class)
            ->setArguments([
                new AbstractArgument('senders service locator'),
                new Reference(self::RETRY_STRATEGY_LOCATOR),
                new AbstractArgument('failure transports'),
            ])
            ->addTag(self::SUBSCRIBER_TAG);

        $container->register(self::STOP_EXCEPTION_LISTENER, StopWorkerOnCustomStopExceptionListener::class)
            ->addTag(self::SUBSCRIBER_TAG);

        // `memory_reset_peak_usage()` needs PHP 8.2, below the framework's PHP floor.
        $container->register(self::RESET_MEMORY_LISTENER, ResetMemoryUsageListener::class)
            ->addTag(self::SUBSCRIBER_TAG);
    }

    private static function registerRoutableBus(ContainerBuilder $container): void
    {
        $container->register('messenger.routable_message_bus', RoutableMessageBus::class)
            ->setArguments([
                new AbstractArgument('message bus locator'),
                new Reference('messenger.default_bus'),
            ]);

        $container->register('messenger.redispatch_message_handler', RedispatchMessageHandler::class)
            ->setArguments([new Reference('messenger.default_bus')])
            ->addTag(MessengerAutoconfiguration::HANDLER_TAG, ['sign' => true]);
    }

    private static function registerScheduler(ContainerBuilder $container): void
    {
        $container->register('scheduler.messenger.service_call_message_handler', ServiceCallMessageHandler::class)
            ->setArguments([new ServiceLocatorArgument(new TaggedIteratorArgument('scheduler.task', needsIndexes: true))])
            ->addTag(MessengerAutoconfiguration::HANDLER_TAG, ['sign' => true]);

        $providers = new ServiceLocatorArgument(new TaggedIteratorArgument('scheduler.schedule_provider', 'name', needsIndexes: true));

        $container->register('scheduler.messenger_transport_factory', SchedulerTransportFactory::class)
            ->setArguments([$providers, new Reference(SymfonyClockInterface::class)])
            ->addTag(MessengerAutoconfiguration::TRANSPORT_FACTORY_TAG);

        $container->register('scheduler.event_listener', DispatchSchedulerEventListener::class)
            ->setArguments([$providers, new Reference(self::EVENT_DISPATCHER), new Reference(self::RECEIVER_LOCATOR)])
            ->addTag(self::SUBSCRIBER_TAG);
    }

    private static function registerResetter(ContainerBuilder $container): void
    {
        $class = self::servicesResetterClass();

        if ($class === null || $container->has(self::SERVICES_RESETTER)) {
            return;
        }

        $container->register(self::SERVICES_RESETTER, $class)
            ->setArguments([new IteratorArgument([]), []]);

        $container->register(self::RESET_SERVICES_LISTENER, ResetServicesListener::class)
            ->setArguments([new Reference(self::SERVICES_RESETTER)]);
    }
}
