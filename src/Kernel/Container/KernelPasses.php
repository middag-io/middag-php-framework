<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Container;

use Middag\Framework\Bus\DependencyInjection\DropTransportsParameterPass;
use Middag\Framework\Bus\DependencyInjection\MessageRoutingPass;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\ProfilingMiddlewarePass;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Middag\Framework\Bus\DependencyInjection\UserContextMiddlewarePass;
use Middag\Framework\Bus\Worker\WorkerServices;
use Middag\Framework\Http\ArgumentResolver\ArgumentResolverDefinitions;
use Middag\Framework\Http\DependencyInjection\AccessConfigurationPass;
use Middag\Framework\Http\DependencyInjection\ReservedListenerPriorityPass;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Serializer\RequestSerializerDefinitions;
use Middag\Framework\Kernel\Contract\FacadeInterface;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Contract\HookRegisterInterface;
use Middag\Framework\Kernel\Facade\FacadeSwapPass;
use Middag\Framework\Privacy\DependencyInjection\PersonalDataPass;
use Middag\Framework\Shared\Util\Environment;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\DependencyInjection\RemoveEmptyControllerArgumentLocatorsPass;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Messenger\DependencyInjection\MessengerPass;
use Symfony\Component\Scheduler\DependencyInjection\AddScheduleMessengerPass;

/**
 * Adds the framework's compiler passes and the event dispatcher to any
 * `ContainerBuilder`, last before the compile: the facade swap and the
 * visibility pass ({@see FacadeSwapPass::register()}), the passes of the HTTP
 * kernel (controller and route middleware locators, Symfony's controller
 * argument passes, the reserved listener range) and
 * {@see EventDispatcherRegistrar::register()}, which is idempotent. It also
 * registers the HTTP kernel services ({@see HttpKernelFactory::register()}),
 * which need those passes and the dispatcher; a host registers its own
 * bindings (route collection, authenticator, renderer, logger) before it.
 *
 * In the `test` environment it also adds {@see TestServiceContainerPass},
 * the `test.service_container` locator of the private services.
 *
 * `ContainerFactory::build()` calls it. A host that builds its own
 * `ContainerBuilder` calls it too, once.
 *
 * @api
 */
final class KernelPasses
{
    /** The tag autoconfigured on every `HookRegisterInterface` service. */
    public const string HOOK_REGISTER_TAG = 'middag.hook_register';

    /** The locator of the module hooks, keyed by class; a host entry, read by module boot. */
    public const string HOOK_REGISTER_LOCATOR = 'middag.hook_register_locator';

    /**
     * Ids that host code reads by id and that may be Symfony aliases, which
     * carry no `middag.host_entry` tag: the HTTP kernel entry, the request
     * stack, the validator service, the host's PSR-3 logger, and the hook
     * locator and hook manager that module boot reads. A listed id the builder
     * does not register stays absent.
     *
     * @var list<string>
     */
    private const array HOST_ENTRY_IDS = [
        HttpKernelInterface::class,
        RequestStack::class,
        RequestSerializerDefinitions::VALIDATOR_ID,
        LoggerInterface::class,
        self::HOOK_REGISTER_LOCATOR,
        HookManagerInterface::class,
    ];

    /**
     * @param iterable<class-string<FacadeInterface>> $facadeClasses the facades whose accessors become swappable
     */
    public static function register(ContainerBuilder $container, iterable $facadeClasses = []): void
    {
        $facades = [];

        foreach ($facadeClasses as $facade) {
            $facades[] = $facade;
        }

        // What is wrong in the configuration is told at once, at the end of the
        // removing passes.
        MissingReferencesPass::register($container);

        // FacadeSwapPass::register() with the host entries listed by id: the
        // swap pass at -8, then the visibility pass at -16.
        $container->addCompilerPass(new FacadeSwapPass(array_values(array_unique($facades))), PassConfig::TYPE_BEFORE_OPTIMIZATION, FacadeSwapPass::PRIORITY);
        $container->addCompilerPass(new HostVisibilityPass(self::HOST_ENTRY_IDS), PassConfig::TYPE_BEFORE_OPTIMIZATION, HostVisibilityPass::PRIORITY);

        // The one call site of the HTTP kernel services (FW-001): they need the
        // event dispatcher and the passes below, both owned here, and run after
        // the host's bindings and FrameworkDefaults (the logging redactor), so
        // every guarded service the host bound first wins.
        HttpKernelFactory::register($container);
        self::registerHookLocator($container);
        PersonalDataPass::register($container);
        $container->addCompilerPass(new ApplicationMailPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $container->addCompilerPass(new OnePasswordHasherPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->addCompilerPass(new OutsideTransactionPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $container->addCompilerPass(new SyntheticDecorationPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, SyntheticDecorationPass::PRIORITY);
        self::registerHttpPasses($container);
        self::registerMessengerPasses($container);
        EventDispatcherRegistrar::register($container);

        // The test-services locator exists in the test environment only: the
        // container's own kernel.environment when the composition set one.
        $environment = $container->hasParameter('kernel.environment') ? $container->getParameter('kernel.environment') : null;
        TestServiceContainerPass::register($container, \is_string($environment) ? $environment : Environment::getEnvironment());

        // The worker factory reads the shared dispatcher and the default bus, so it
        // is bound once both exist; a container with no messenger bus has no worker.
        if ($container->has('messenger.default_bus')) {
            WorkerServices::register($container);
        }
    }

    /**
     * Module hooks are private services like the rest: module boot reaches
     * them through one locator of the services tagged `middag.hook_register`,
     * which autoconfiguration adds to every `HookRegisterInterface` service.
     */
    private static function registerHookLocator(ContainerBuilder $container): void
    {
        $container->registerForAutoconfiguration(HookRegisterInterface::class)->addTag(self::HOOK_REGISTER_TAG);
        $container->addCompilerPass(new TaggedLocatorPass(self::HOOK_REGISTER_TAG, self::HOOK_REGISTER_LOCATOR), PassConfig::TYPE_BEFORE_OPTIMIZATION);
    }

    /**
     * The passes of the HTTP kernel: the controller and route middleware
     * locators, one locator per tag of the own value resolvers, Symfony's passes
     * that build the controller argument locators and sort the value resolvers,
     * and the guard of the reserved listener range. Every pass does nothing on a
     * builder that has no kernel services.
     */
    private static function registerHttpPasses(ContainerBuilder $container): void
    {
        // ControllerLocatorPass, one TaggedLocatorPass per tag of the own
        // resolvers, RegisterControllerArgumentLocatorsPass and
        // ControllerArgumentValueResolverPass, all in TYPE_BEFORE_OPTIMIZATION.
        ArgumentResolverDefinitions::registerPasses($container);

        $container->addCompilerPass(new RouteMiddlewareLocatorPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);

        // Fails the boot for an action that declares access no bound port can
        // decide; priority 0, after the passes that tag the controllers.
        $container->addCompilerPass(new AccessConfigurationPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $container->addCompilerPass(new RemoveEmptyControllerArgumentLocatorsPass(), PassConfig::TYPE_BEFORE_REMOVING);

        // The attribute listener pass reads the `addListener` calls that
        // RegisterListenersPass (priority 0) writes, so it runs after it; the
        // class exists on Symfony 8.x only.
        $attributesPass = 'Symfony\Component\HttpKernel\DependencyInjection\ControllerAttributesListenerPass';

        if (class_exists($attributesPass)) {
            $container->addCompilerPass(new $attributesPass(), PassConfig::TYPE_BEFORE_REMOVING, -5);
        }

        $container->addCompilerPass(new ReservedListenerPriorityPass(), PassConfig::TYPE_BEFORE_REMOVING, -10);
    }

    /**
     * The passes of FW-008. Symfony's `AddScheduleMessengerPass` runs first, as
     * under FrameworkBundle, because it registers the schedule receivers that
     * `MessengerPass` reads; `MessengerPass` does nothing for a container with no
     * `messenger.bus` tag and no `messenger.receiver_locator`, so adding it to
     * every container is harmless. {@see MessageRoutingPass} runs at priority 10,
     * below Symfony's autoconfiguration (100), so it sees the `messenger.message`
     * tags, and above the passes at 0. Symfony's `ResettableServicePass`
     * (priority -32, the one FrameworkBundle uses on 7.4 and ServicesBundle on
     * 8.1) fills `services_resetter` with the `kernel.reset` services.
     */
    private static function registerMessengerPasses(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new MessageRoutingPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, MessageRoutingPass::PRIORITY);
        $container->addCompilerPass(new DropTransportsParameterPass(), PassConfig::TYPE_AFTER_REMOVING, DropTransportsParameterPass::PRIORITY);
        $container->addCompilerPass(new ProfilingMiddlewarePass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, ProfilingMiddlewarePass::PRIORITY);
        $container->addCompilerPass(new UserContextMiddlewarePass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, UserContextMiddlewarePass::PRIORITY);
        RecurringCommandPass::register($container);
        $container->addCompilerPass(new AddScheduleMessengerPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $container->addCompilerPass(new MessengerPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);

        $resettable = MessengerDefinitions::resettableServicePassClass();

        if ($resettable !== null) {
            $container->addCompilerPass(new $resettable(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -32);
        }
    }
}
