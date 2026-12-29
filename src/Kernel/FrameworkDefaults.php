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

use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Bus\DependencyInjection\MessengerServices;
use Middag\Framework\Bus\NullUserContextResolver;
use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Form\ConditionEvaluator;
use Middag\Framework\Form\Contract\FormValidatorInterface;
use Middag\Framework\Form\EntitySourceRegistry;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Renderer\InertiaFieldMapper;
use Middag\Framework\Form\Renderer\InertiaRenderer;
use Middag\Framework\Form\Renderer\RendererRegistry;
use Middag\Framework\Form\Schema\FieldSchemaReader;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Http\Auth\ActingUser;
use Middag\Framework\Http\Client\RequestIdHttpClient;
use Middag\Framework\Http\HttpClientFactory;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Serializer\RequestSerializerDefinitions;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Container\LateService;
use Middag\Framework\Kernel\Contract\FacadeInterface;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\Framework\Kernel\Manager\HookManager;
use Middag\Framework\Logging\Console\DebugLogCommand;
use Middag\Framework\Logging\Contract\ActorResolverInterface;
use Middag\Framework\Logging\Contract\OriginResolverInterface;
use Middag\Framework\Logging\DebugSwitch;
use Middag\Framework\Logging\LoggerFactory;
use Middag\Framework\Logging\LogTrace;
use Middag\Framework\Logging\NullActorResolver;
use Middag\Framework\Logging\NullOriginResolver;
use Middag\Framework\Logging\Resolver\LogChannelBinder;
use Middag\Framework\Logging\WorkInHand;
use Middag\Framework\Mail\MailerFactory;
use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use Middag\Framework\Observability\NullErrorReporter;
use Middag\Framework\Observability\RequestId;
use Middag\Framework\Persistence\Contract\EntityTypeRegistryInterface;
use Middag\Framework\Persistence\Entity\EntityTypeRegistry;
use Middag\Framework\Persistence\Loader\EntityTypeRegistrar;
use Middag\Framework\Persistence\Query\ListReader;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;
use Middag\Framework\Shared\Date\IsoDateParser;
use Middag\Framework\Shared\Date\UtcInputTimeZoneProvider;
use Middag\Framework\Translation\Console\CompareTranslationsCommand;
use Middag\Framework\Translation\MissingTexts;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Framework\Translation\ScreenText;
use Middag\Framework\Translation\StandaloneTranslator;
use Middag\Framework\Translation\TranslationProbeInterface;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface as Psr18ClientInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface as SymfonyClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The framework's default bindings: clock, cache, hook manager, form pipeline,
 * message bus and scheduler, entity-type registry and logging, each guarded so a binding
 * the host or the component already made wins.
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
     * binding is guarded, so an id the host or the component already defined
     * wins.
     *
     * The hook manager of FW-007 is bound for every host under
     * `HookManagerInterface`, unless the id is already bound: a host or
     * component binding wins.
     *
     * `HookFacade` is returned when a hook manager is bound, unless
     * `$facadeClasses` already holds a subclass of it: a plugin's own hook
     * facade, in its own slot, replaces the default one. A composition off the
     * default slot (`$defaultSlot` false: a plugin with its own facade base)
     * is not handed `HookFacade` for the hook manager this method registers,
     * so the default binding never forces it to declare a hook facade; when
     * the composition bound the hook manager itself, `HookFacade` is returned
     * as before and the facade-base rules apply to it.
     *
     * @param list<class-string<FacadeInterface>> $facadeClasses the facade classes the composition already has
     * @param bool                                $defaultSlot   whether the composition resolves its facades through the default slot
     *
     * @return list<class-string<FacadeInterface>> the framework facades to hand to `KernelPasses::register()`
     */
    public static function register(ContainerBuilder $container, array $facadeClasses = [], bool $defaultSlot = true): array
    {
        $hookManagerBound = $container->has(HookManagerInterface::class);

        if (!$hookManagerBound) {
            $container->register(HookManagerInterface::class, HookManager::class)
                ->setArguments([new Reference(LoggerInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE)])
                ->setArgument('$debug', '%kernel.debug%');
        }

        if (!$container->has(ClockInterface::class)) {
            $container->register(ClockInterface::class, NativeClock::class);
        }

        self::registerCacheDefaults($container);
        self::registerInfrastructureDefaults($container);

        self::registerSymfonyClock($container);
        self::registerFormDefaults($container);
        self::registerBusDefaults($container);
        self::registerPersistenceDefaults($container);
        self::registerLoggingDefaults($container);
        self::bindLogChannels($container);
        self::tagHostEntries($container);

        if (!$hookManagerBound && !$defaultSlot) {
            return [];
        }

        foreach ($facadeClasses as $class) {
            if (is_subclass_of($class, HookFacade::class)) {
                return [];
            }
        }

        return [HookFacade::class];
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
            $container->register(NativePasswordHasher::class, NativePasswordHasher::class);
            $container->setAlias(PasswordHasherInterface::class, NativePasswordHasher::class);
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
                ]);
        }

        if (!$container->has(MailerInterface::class)) {
            $container->register(MailerInterface::class, Mailer::class)
                ->setArguments([
                    new Reference(TransportInterface::class),
                    null,
                    new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                ]);
        }

        if (!$container->has(HttpClientInterface::class)) {
            $container->register(HttpClientInterface::class, RequestIdHttpClient::class)
                ->setArguments([
                    (new Definition(HttpClientInterface::class))->setFactory([HttpClientFactory::class, 'create']),
                    new Reference(RequestId::class),
                ]);
        }

        if (!$container->has(Psr18ClientInterface::class)) {
            $container->register(Psr18ClientInterface::class, Psr18ClientInterface::class)
                ->setFactory([HttpClientFactory::class, 'createPsr18'])
                ->setArguments([new Reference(HttpClientInterface::class)]);
        }

        StandaloneTranslator::register($container);
    }

    /**
     * Give Symfony's clock contract the time of the PSR-20 clock, so services
     * can type either one. It is a service over that clock, and not an alias:
     * a product may bind its own PSR-20 clock after these defaults, and that
     * one may not implement Symfony's contract.
     */
    private static function registerSymfonyClock(ContainerBuilder $container): void
    {
        if (!$container->has(SymfonyClockInterface::class)) {
            $container->register(SymfonyClockInterface::class, Clock::class)
                ->setArguments([new Reference(ClockInterface::class)]);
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
     * A definition gets the `middag.host_entry` tag. An alias carries no tag:
     * `KernelPasses` lists `LoggerInterface::class` in the constructor of the
     * `HostVisibilityPass`, which publishes the alias.
     */
    private static function tagHostEntries(ContainerBuilder $container): void
    {
        if ($container->hasAlias(LoggerInterface::class) || !$container->hasDefinition(LoggerInterface::class)) {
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
            $container->register(ConditionEvaluator::class, ConditionEvaluator::class);
        }

        // The one validator of the container (translated through the bound
        // TranslatorInterface, domain `validators`); a host binding wins.
        RequestSerializerDefinitions::registerValidator($container);

        HttpKernelFactory::registerViolationKeyMap($container);

        // The date input rule's single configuration point (UTC by default):
        // the time zone a date-time typed without an offset is read in.
        if (!$container->has(InputTimeZoneProviderInterface::class)) {
            $container->register(UtcInputTimeZoneProvider::class, UtcInputTimeZoneProvider::class);
            $container->setAlias(InputTimeZoneProviderInterface::class, UtcInputTimeZoneProvider::class);
        }

        if (!$container->has(IsoDateParser::class)) {
            $container->register(IsoDateParser::class, IsoDateParser::class)
                ->setArguments([new Reference(InputTimeZoneProviderInterface::class)]);
        }

        if (!$container->has(FormValidator::class)) {
            $container->register(FormValidator::class, FormValidator::class)
                ->setArguments([new Reference(ConditionEvaluator::class), new Reference(ValidatorInterface::class)])
                ->setArgument('$timeZones', new Reference(InputTimeZoneProviderInterface::class))
                // The application binds the registry, when it has a picker.
                ->setArgument('$sources', new Reference(EntitySourceRegistry::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
                // Messages re-rendered without a private value keep the locale.
                ->setArgument('$messages', (new Definition(ViolationMessages::class))
                    ->setArgument('$keyMap', new Reference(ViolationKeyMap::class))
                    ->setArgument('$translator', new Reference(TranslatorInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE)));
        }

        // The @api contract every AbstractForm constructor takes; a host that
        // bound its own validator in configure() keeps it.
        if (!$container->has(FormValidatorInterface::class)) {
            $container->setAlias(FormValidatorInterface::class, FormValidator::class);
        }

        if (!$container->has(ScreenText::class)) {
            StandaloneTranslator::registerMissingTexts($container);
            $container->register(ScreenText::class, ScreenText::class)->setArguments([
                new Reference(TranslatorInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                new Reference(TranslationProbeInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                new Reference(MissingTexts::class),
            ]);
        }

        if (!$container->has(InertiaFieldMapper::class)) {
            $container->register(InertiaFieldMapper::class, InertiaFieldMapper::class)
                ->setArgument('$sources', new Reference(EntitySourceRegistry::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
                ->setArgument('$texts', new Reference(ScreenText::class));
        }

        if (!$container->has(InertiaRenderer::class)) {
            $container->register(InertiaRenderer::class, InertiaRenderer::class)
                ->setArguments([new Reference(InertiaFieldMapper::class)])
                ->addTag(RendererRegistry::TAG, ['priority' => 100]);
        }

        if (!$container->has(RendererRegistry::class)) {
            $container->register(RendererRegistry::class, RendererRegistry::class)
                ->setArguments([new TaggedIteratorArgument(RendererRegistry::TAG)]);
        }

        if (!$container->has(FieldSchemaReader::class)) {
            $container->register(FieldSchemaReader::class, FieldSchemaReader::class);
        }
    }

    /**
     * Register the framework's default command/message bus so a standalone app
     * gets a working {@see MessageBusInterface} with no hand-wiring.
     *
     * One bus, `messenger.bus.default`, assembled by definitions that mirror
     * FrameworkBundle ({@see MessengerServices}): a message with no route is
     * handled inline. A component that wants transports calls
     * `MessengerDefinitions::register()` and `MessengerConfigurator::configure()`
     * itself, before this method; every step is guarded, so it wins.
     */
    private static function registerBusDefaults(ContainerBuilder $container): void
    {
        MessengerServices::register($container);
    }

    /**
     * Register the framework's default entity-type registry plus the standalone
     * {@see EntityTypeRegistrar}, so a no-core app can populate the registry from
     * its own `#[EntityType]` (or `EntityTypeInterface`) classes and have the
     * entity picker resolve them.
     *
     * The registry is framework code, outside any component's discovery, so it
     * is bound here explicitly. Guarded — an adapter/core that owns its own registry wins.
     */
    private static function registerPersistenceDefaults(ContainerBuilder $container): void
    {
        if (!$container->has(EntityTypeRegistryInterface::class)) {
            $container->register(EntityTypeRegistry::class, EntityTypeRegistry::class);
            $container->setAlias(EntityTypeRegistryInterface::class, EntityTypeRegistry::class);
        }

        if (!$container->has(EntityTypeRegistrar::class)) {
            $container->register(EntityTypeRegistrar::class, EntityTypeRegistrar::class)
                ->setArguments([new Reference(EntityTypeRegistryInterface::class)]);
        }

        if (!$container->has(ListReader::class)) {
            $container->register(ListReader::class, ListReader::class);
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
     *
     * {@see LogTrace} reads the version and the environment from the parameters
     * that the host or the application sets.
     */
    private static function registerLoggingDefaults(ContainerBuilder $container): void
    {
        if (!$container->has(RequestId::class)) {
            $container->register(RequestId::class, RequestId::class);
        }

        foreach ([LogTrace::VERSION_PARAMETER, LogTrace::ENVIRONMENT_PARAMETER] as $parameter) {
            if (!$container->hasParameter($parameter)) {
                $container->setParameter($parameter, LogTrace::UNKNOWN);
            }
        }

        if (!$container->has(LogTrace::class)) {
            $container->register(LogTrace::class, LogTrace::class)
                ->setArguments([
                    new Reference(RequestId::class),
                    '%' . LogTrace::VERSION_PARAMETER . '%',
                    '%' . LogTrace::ENVIRONMENT_PARAMETER . '%',
                    // A closure: the resolver can itself need the logger.
                    LateService::argument($container, 'middag.log.acting_user', new Reference(ActingUser::class)),
                ]);
        }

        HttpKernelFactory::registerActingUser($container);

        if (!$container->has(ActorResolverInterface::class)) {
            $container->register(NullActorResolver::class, NullActorResolver::class);
            $container->setAlias(ActorResolverInterface::class, NullActorResolver::class);
        }

        if (!$container->has(OriginResolverInterface::class)) {
            if (!$container->has(WorkInHand::class)) {
                $container->register(WorkInHand::class, WorkInHand::class);
            }

            $container->register(NullOriginResolver::class, NullOriginResolver::class)
                ->setArguments([new Reference(WorkInHand::class)]);
            $container->setAlias(OriginResolverInterface::class, NullOriginResolver::class);
        }

        if (!$container->has(ErrorReporterInterface::class)) {
            $container->register(NullErrorReporter::class, NullErrorReporter::class);
            $container->setAlias(ErrorReporterInterface::class, NullErrorReporter::class);
        }

        if (!$container->has(UserContextResolverInterface::class)) {
            $container->register(NullUserContextResolver::class, NullUserContextResolver::class);
            $container->setAlias(UserContextResolverInterface::class, NullUserContextResolver::class);
        }

        self::registerDebugSwitch($container);

        if (!$container->has(LoggerFactory::class)) {
            $container->register(LoggerFactory::class, LoggerFactory::class)
                ->setArguments([
                    sys_get_temp_dir(),
                    new Reference(ActorResolverInterface::class),
                    new Reference(OriginResolverInterface::class),
                    false,
                ])
                ->setArgument('$trace', new Reference(LogTrace::class))
                ->setArgument('$debug', new Reference(DebugSwitch::class))
                // A host adapter reads the factory by id to open its channels.
                ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        }
    }

    /**
     * The detailed log of one part, off until somebody turns it on, and always on
     * with `kernel.debug`. The command that turns it on needs `symfony/console`.
     */
    private static function registerDebugSwitch(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('kernel.debug')) {
            $container->setParameter('kernel.debug', false);
        }

        // Only the composition with no host has a default logger that asks the switch.
        if (!$container->hasParameter(DebugLogCommand::APP_PARAMETER)) {
            $container->setParameter(DebugLogCommand::APP_PARAMETER, false);
        }

        if (!$container->has(DebugSwitch::class)) {
            // A closure: the pool can itself need the logger.
            $container->register(DebugSwitch::class, DebugSwitch::class)
                ->setArguments([
                    LateService::argument($container, 'middag.log.debug_pool', new Reference(CacheBindings::SERVICE_ID)),
                    new Reference(ClockInterface::class),
                    '%kernel.debug%',
                ]);
        }

        if (class_exists(Command::class)) {
            $container->register('middag.command.log_debug', DebugLogCommand::class)
                ->setArguments([new Reference(DebugSwitch::class), new Reference(LoggerFactory::class), '%' . DebugLogCommand::APP_PARAMETER . '%'])
                ->addTag('console.command', ['command' => DebugLogCommand::NAME])
                ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
            $container->register('middag.command.translations_compare', CompareTranslationsCommand::class)
                ->addTag('console.command', ['command' => CompareTranslationsCommand::NAME])
                ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        }
    }
}
