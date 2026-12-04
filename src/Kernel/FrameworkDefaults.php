<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel;

use Middag\Framework\Bus\Command\CommandWorker;
use Middag\Framework\Bus\Contract\MessageBusInterface;
use Middag\Framework\Bus\Contract\ScheduleReaderInterface;
use Middag\Framework\Bus\MessageBus;
use Middag\Framework\Bus\MessageBusFactory;
use Middag\Framework\Bus\Schedule\CronFieldMatcher;
use Middag\Framework\Bus\Schedule\ScheduleReader;
use Middag\Framework\Bus\Schedule\ScheduleRunner;
use Middag\Framework\Bus\Transport\InMemoryTransport;
use Middag\Framework\Bus\Transport\TransportLocator;
use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Form\ConditionEvaluator;
use Middag\Framework\Form\Contract\FormValidatorInterface;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Renderer\InertiaFieldMapper;
use Middag\Framework\Form\Renderer\InertiaRenderer;
use Middag\Framework\Form\Renderer\RendererRegistry;
use Middag\Framework\Form\Schema\FieldSchemaReader;
use Middag\Framework\Http\HttpClientFactory;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Contract\FacadeInterface;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\Framework\Logging\Contract\ActorResolverInterface;
use Middag\Framework\Logging\Contract\OriginResolverInterface;
use Middag\Framework\Logging\LoggerFactory;
use Middag\Framework\Logging\NullActorResolver;
use Middag\Framework\Logging\NullOriginResolver;
use Middag\Framework\Logging\Resolver\LogChannelBinder;
use Middag\Framework\Mail\MailerFactory;
use Middag\Framework\Persistence\Contract\EntityTypeRegistryInterface;
use Middag\Framework\Persistence\Entity\EntityTypeRegistry;
use Middag\Framework\Persistence\Loader\EntityTypeRegistrar;
use Middag\Framework\Translation\StandaloneTranslator;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface as Psr18ClientInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Symfony\Component\Clock\ClockInterface as SymfonyClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The framework's default bindings: clock, cache, form pipeline, message bus
 * and scheduler, entity-type registry and logging, each guarded so a binding
 * the host or the product already made wins.
 *
 * The HTTP kernel services are not registered here: they need the event
 * dispatcher and the compiler passes that {@see KernelPasses::register()} owns,
 * so that call is the one call site of
 * {@see HttpKernelFactory::register()}.
 *
 * `ContainerFactory::build()` calls it after discovery and after
 * `BootstrapInterface::configure()`. A host that builds its own
 * `ContainerBuilder` calls it at the same point, before
 * `KernelPasses::register()`.
 *
 * The bindings are public until the container turns private by default.
 *
 * @api
 */
final class FrameworkDefaults
{
    /**
     * Register the framework's default bindings, then the framework facades
     * the container can serve.
     *
     * Call it after discovery and after the host's own definitions: every
     * binding is guarded, so an id the host or the product already defined
     * wins.
     *
     * @return list<class-string<FacadeInterface>> the framework facades to hand to `KernelPasses::register()`
     */
    public static function register(ContainerBuilder $container): array
    {
        if (!$container->has(ClockInterface::class)) {
            $container->register(ClockInterface::class, NativeClock::class)
                ->setPublic(true);
        }

        self::registerCacheDefaults($container);
        self::registerInfrastructureDefaults($container);

        self::registerClockAlias($container);
        self::registerFormDefaults($container);
        self::registerBusDefaults($container);
        self::registerPersistenceDefaults($container);
        self::registerLoggingDefaults($container);
        self::bindLogChannels($container);
        self::tagHostEntries($container);

        return $container->has(HookManagerInterface::class) ? [HookFacade::class] : [];
    }

    /**
     * Bind `cache.app` and its PSR-16 and Contracts views (FW-023). The kernel
     * cache directory and environment come from the `kernel.cache_dir` and
     * `kernel.environment` parameters when the host sets them.
     */
    private static function registerCacheDefaults(ContainerBuilder $container): void
    {
        $directory = $container->hasParameter('kernel.cache_dir') ? $container->getParameter('kernel.cache_dir') : null;
        $environment = $container->hasParameter('kernel.environment') ? $container->getParameter('kernel.environment') : 'prod';

        CacheBindings::register(
            $container,
            \is_string($directory) ? $directory : null,
            \is_string($environment) ? $environment : 'prod',
        );
    }

    /**
     * Bind the Symfony contracts for the password hasher, mail, HTTP client
     * and translation (FW-023). Each binding is guarded: a host binding wins.
     */
    private static function registerInfrastructureDefaults(ContainerBuilder $container): void
    {
        if (!$container->has(PasswordHasherInterface::class)) {
            $container->register(NativePasswordHasher::class, NativePasswordHasher::class)
                ->setPublic(true);
            $container->setAlias(PasswordHasherInterface::class, NativePasswordHasher::class)
                ->setPublic(true);
        }

        // The standalone mailer drops mail over null://null; a host binds its
        // own TransportInterface (an AbstractHostTransport subclass).
        if (!$container->has(TransportInterface::class)) {
            $container->register(TransportInterface::class, TransportInterface::class)
                ->setFactory([MailerFactory::class, 'transport'])
                ->setArguments([
                    MailerFactory::DEFAULT_DSN,
                    new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    new Reference(LoggerInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                ])
                ->setPublic(true);
        }

        if (!$container->has(MailerInterface::class)) {
            $container->register(MailerInterface::class, Mailer::class)
                ->setArguments([
                    new Reference(TransportInterface::class),
                    null,
                    new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                ])
                ->setPublic(true);
        }

        if (!$container->has(HttpClientInterface::class)) {
            $container->register(HttpClientInterface::class, HttpClientInterface::class)
                ->setFactory([HttpClientFactory::class, 'create'])
                ->setPublic(true);
        }

        if (!$container->has(Psr18ClientInterface::class)) {
            $container->register(Psr18ClientInterface::class, Psr18ClientInterface::class)
                ->setFactory([HttpClientFactory::class, 'createPsr18'])
                ->setArguments([new Reference(HttpClientInterface::class)])
                ->setPublic(true);
        }

        StandaloneTranslator::register($container);
    }

    /**
     * Alias Symfony's clock contract to the PSR-20 clock when the bound clock
     * implements it, so services can type either one.
     */
    private static function registerClockAlias(ContainerBuilder $container): void
    {
        if ($container->has(SymfonyClockInterface::class)) {
            return;
        }

        $class = $container->findDefinition(ClockInterface::class)->getClass();

        if ($class !== null && is_a($class, SymfonyClockInterface::class, true)) {
            $container->setAlias(SymfonyClockInterface::class, ClockInterface::class)
                ->setPublic(true);
        }
    }

    /**
     * Wire the `#[LogChannel]` logger of every discovered service, now that
     * the `LoggerFactory` binding is settled.
     */
    private static function bindLogChannels(ContainerBuilder $container): void
    {
        foreach (array_keys($container->findTaggedServiceIds(ServiceDiscovery::LOG_CHANNEL_TAG)) as $id) {
            $definition = $container->getDefinition($id);
            $class = $definition->getClass();

            if ($class !== null && class_exists($class)) {
                LogChannelBinder::apply($container, $definition, new ReflectionClass($class));
            }
        }
    }

    /**
     * Make the host's PSR-3 logger readable by `LoggerInterface::class`: code
     * outside the container (the facade slot warning) reads it by that id.
     * A definition gets the `middag.host_entry` tag; an alias is published
     * itself, because Symfony removes a private alias at compile and a tag on
     * its target would publish only the target id.
     */
    private static function tagHostEntries(ContainerBuilder $container): void
    {
        if ($container->hasAlias(LoggerInterface::class)) {
            $container->getAlias(LoggerInterface::class)->setPublic(true);

            return;
        }

        if (!$container->hasDefinition(LoggerInterface::class)) {
            return;
        }

        $definition = $container->getDefinition(LoggerInterface::class);

        if (!$definition->hasTag(HostVisibilityPass::HOST_ENTRY_TAG)) {
            $definition->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        }
    }

    /**
     * Register the framework's default form pipeline (validation + Inertia
     * rendering) so hosts never hand-wire these internal collaborators.
     *
     * The concrete validator/renderer classes are @internal; binding them here
     * (each guarded) keeps the host composition root free of internal type
     * references while leaving every binding overridable — register your own
     * in the host's `configure()` (which runs before the defaults) to
     * substitute a different render target.
     */
    private static function registerFormDefaults(ContainerBuilder $container): void
    {
        if (!$container->has(ConditionEvaluator::class)) {
            $container->register(ConditionEvaluator::class, ConditionEvaluator::class)
                ->setPublic(true);
        }

        if (!$container->has(FormValidator::class)) {
            $arguments = [new Reference(ConditionEvaluator::class)];

            // Route validation messages through the host translator when one is
            // bound; standalone apps without it keep the default English messages.
            if ($container->has(TranslatorInterface::class)) {
                $arguments[] = new Reference(TranslatorInterface::class);
            }

            $container->register(FormValidator::class, FormValidator::class)
                ->setArguments($arguments)
                ->setPublic(true);
        }

        // The @api contract every AbstractForm constructor takes; a host that
        // bound its own validator in configure() keeps it.
        if (!$container->has(FormValidatorInterface::class)) {
            $container->setAlias(FormValidatorInterface::class, FormValidator::class)
                ->setPublic(true);
        }

        if (!$container->has(InertiaFieldMapper::class)) {
            $container->register(InertiaFieldMapper::class, InertiaFieldMapper::class)
                ->setPublic(true);
        }

        if (!$container->has(InertiaRenderer::class)) {
            $container->register(InertiaRenderer::class, InertiaRenderer::class)
                ->setArguments([new Reference(InertiaFieldMapper::class)])
                ->setPublic(true);
        }

        if (!$container->has(RendererRegistry::class)) {
            $container->register(RendererRegistry::class, RendererRegistry::class)
                ->setArguments([[new Reference(InertiaRenderer::class)]])
                ->setPublic(true);
        }

        if (!$container->has(FieldSchemaReader::class)) {
            $container->register(FieldSchemaReader::class, FieldSchemaReader::class)
                ->setPublic(true);
        }
    }

    /**
     * Register the framework's default command/message bus so a standalone app
     * gets a working {@see MessageBusInterface} with no hand-wiring.
     *
     * One bus, two paths: a message with no `#[AsMessage]` is handled inline at
     * dispatch; a message marked `#[AsMessage('async')]` is routed to the
     * `async` transport and drained later by {@see CommandWorker}. Routing uses
     * an EMPTY-map Symfony {@see SendersLocator}, which falls back to reading
     * `#[AsMessage]` off the message class — so the attribute, not config,
     * decides. Handlers resolve by convention ({Command}Handler) against the
     * container itself.
     *
     * Every binding is guarded, so an adapter that registers its own bus,
     * transport or senders wins. Rebind {@see InMemoryTransport} (or the
     * {@see TransportLocator} `async` alias) to a durable transport
     * (Doctrine/AMQP/Redis) for cross-process async.
     */
    private static function registerBusDefaults(ContainerBuilder $container): void
    {
        if (!$container->has(InMemoryTransport::class)) {
            $container->register(InMemoryTransport::class, InMemoryTransport::class)
                ->setPublic(true);
        }

        if (!$container->has(TransportLocator::class)) {
            $container->register(TransportLocator::class, TransportLocator::class)
                ->setArguments([['async' => new Reference(InMemoryTransport::class)]])
                ->setPublic(true);
        }

        if (!$container->has(SendersLocator::class)) {
            $container->register(SendersLocator::class, SendersLocator::class)
                ->setArguments([[], new Reference(TransportLocator::class)])
                ->setPublic(true);
        }

        if (!$container->has(MessageBusFactory::class)) {
            $container->register(MessageBusFactory::class, MessageBusFactory::class)
                ->setPublic(true);
        }

        if (!$container->has(MessageBusInterface::class)) {
            $container->register(MessageBusInterface::class, MessageBus::class)
                ->setFactory([new Reference(MessageBusFactory::class), 'create'])
                ->setArguments([
                    new Reference('service_container'),
                    new Reference(SendersLocator::class),
                ])
                ->setPublic(true);
        }

        if (!$container->has(CommandWorker::class)) {
            $container->register(CommandWorker::class, CommandWorker::class)
                ->setArguments([
                    new Reference(InMemoryTransport::class),
                    new Reference(MessageBusInterface::class),
                ])
                ->setPublic(true);
        }

        // Standalone scheduler: a runner that fires due #[Schedule] commands
        // through the bus on each minute tick (driven by an OS/host cron line).
        if (!$container->has(CronFieldMatcher::class)) {
            $container->register(CronFieldMatcher::class, CronFieldMatcher::class)
                ->setPublic(true);
        }

        if (!$container->has(ScheduleReaderInterface::class)) {
            $container->register(ScheduleReader::class, ScheduleReader::class)
                ->setPublic(true);
            $container->setAlias(ScheduleReaderInterface::class, ScheduleReader::class)
                ->setPublic(true);
        }

        if (!$container->has(ScheduleRunner::class)) {
            $container->register(ScheduleRunner::class, ScheduleRunner::class)
                ->setArguments([
                    new Reference(MessageBusInterface::class),
                    new Reference(ScheduleReaderInterface::class),
                    new Reference(CronFieldMatcher::class),
                    new Reference(ClockInterface::class),
                ])
                ->setPublic(true);
        }
    }

    /**
     * Register the framework's default entity-type registry plus the standalone
     * {@see EntityTypeRegistrar}, so a no-core app can populate the registry from
     * its own `#[EntityType]` (or `EntityTypeInterface`) classes and have the
     * entity picker resolve them.
     *
     * The registry is framework code, outside any product's discovery, so it
     * is bound here explicitly. Guarded — an adapter/core that owns its own registry wins.
     */
    private static function registerPersistenceDefaults(ContainerBuilder $container): void
    {
        if (!$container->has(EntityTypeRegistryInterface::class)) {
            $container->register(EntityTypeRegistry::class, EntityTypeRegistry::class)
                ->setPublic(true);
            $container->setAlias(EntityTypeRegistryInterface::class, EntityTypeRegistry::class)
                ->setPublic(true);
        }

        if (!$container->has(EntityTypeRegistrar::class)) {
            $container->register(EntityTypeRegistrar::class, EntityTypeRegistrar::class)
                ->setArguments([new Reference(EntityTypeRegistryInterface::class)])
                ->setPublic(true);
        }
    }

    /**
     * Register the framework's logging defaults so `#[LogChannel]` resolves and
     * services can inject a logger out of the box.
     *
     * The default {@see LoggerFactory} is DISABLED — every channel resolves to a
     * `NullLogger`, with the null actor/origin resolvers — so logs go nowhere
     * until the app rebinds `LoggerFactory` with a real base path and
     * `enabled: true`. Guarded, so an adapter/app that wires real logging wins.
     */
    private static function registerLoggingDefaults(ContainerBuilder $container): void
    {
        if (!$container->has(ActorResolverInterface::class)) {
            $container->register(NullActorResolver::class, NullActorResolver::class)
                ->setPublic(true);
            $container->setAlias(ActorResolverInterface::class, NullActorResolver::class)
                ->setPublic(true);
        }

        if (!$container->has(OriginResolverInterface::class)) {
            $container->register(NullOriginResolver::class, NullOriginResolver::class)
                ->setPublic(true);
            $container->setAlias(OriginResolverInterface::class, NullOriginResolver::class)
                ->setPublic(true);
        }

        if (!$container->has(LoggerFactory::class)) {
            $container->register(LoggerFactory::class, LoggerFactory::class)
                ->setArguments([
                    sys_get_temp_dir(),
                    new Reference(ActorResolverInterface::class),
                    new Reference(OriginResolverInterface::class),
                    false,
                ])
                ->setPublic(true);
        }
    }
}
