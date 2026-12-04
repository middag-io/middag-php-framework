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

use Middag\Framework\Exception\MiddagLifecycleViolationException;
use Middag\Framework\Http\Inertia\InertiaFactory;
use Middag\Framework\Kernel\Bootstrap\BootRethrowFailurePolicy;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Contract\BootFailurePolicyInterface;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Kernel\Contract\ModuleInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\OwnsModelSlot;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface as SymfonyContainerInterface;
use Symfony\Component\DependencyInjection\LazyProxy\Instantiator\LazyServiceInstantiator;
use Throwable;

/**
 * DI container orchestration engine.
 *
 * Builds the Symfony DI container through a multi-phase process:
 * 1. Register synthetic service placeholders.
 * 2. Discover the product's services with {@see ServiceDiscovery}.
 * 3. Configure via platform-specific BootstrapInterface (its definitions win).
 * 4. Register the guarded {@see FrameworkDefaults} and the framework passes.
 * 5. Compile the container (freeze the dependency graph).
 * 6. Inject synthetic instances (platform globals available only at runtime).
 * 7. Wire facades via {@see AbstractFacade::setFacadeContainer()}.
 *
 * Phases 1-7 run inside {@see self::build()}. Booting modules is a separate
 * step: {@see self::bootModules()} runs each {@see ModuleInterface::boot()}
 * under the configured {@see BootFailurePolicyInterface}.
 *
 * Adapters configure this factory for platform-specific needs;
 * a standalone host builds its container directly through {@see self::build()}
 * and {@see self::bootModules()}. This is the supported boot entry point.
 *
 * {@see self::build()} and {@see self::getContainer()} promise Symfony's
 * `ContainerInterface`, not the `ContainerBuilder` they return today: services
 * stay public and the container is compiled on every boot, but a caller must
 * not rely on builder-only methods (definitions, tags, compiler passes), so a
 * later release can hand out a dumped, cached container. Configure the graph
 * in {@see BootstrapInterface::configure()}, which still receives the builder.
 *
 * @api
 */
final class ContainerFactory
{
    private ?SymfonyContainerInterface $container = null;

    /** @var array<string, object> Synthetic services to inject post-compile. */
    private array $synthetics = [];

    /** True once {@see self::build()} has compiled the container (register phase closed). */
    private bool $built = false;

    private readonly BootFailurePolicyInterface $failurePolicy;

    /**
     * @param null|BootFailurePolicyInterface $failurePolicy the policy for a module that fails to boot
     * @param class-string<Model>             $modelSlot     the Model slot of the product: its `ProductModel` (a class that
     *                                                       uses {@see OwnsModelSlot}), whose event dispatcher
     *                                                       {@see self::build()} sets; the default is the standalone
     *                                                       slot of `Model` itself
     */
    public function __construct(
        ?BootFailurePolicyInterface $failurePolicy = null,
        private readonly string $modelSlot = Model::class,
    ) {
        $this->failurePolicy = $failurePolicy ?? new BootRethrowFailurePolicy();
    }

    /**
     * Build and return the compiled container.
     *
     * Ordering: register synthetic placeholders, discover services via
     * {@see ServiceDiscovery} (when $projectRoot is set), run
     * {@see BootstrapInterface::configure()} (a definition it makes replaces a
     * discovered one), register {@see FrameworkDefaults} and
     * {@see KernelPasses}, then compile() to freeze the graph. Only AFTER compile() are the registered synthetic
     * instances injected, followed by {@see AbstractFacade::setFacadeContainer()}.
     * Booting modules is NOT part of build — call {@see self::bootModules()} separately
     * once the returned container is wired.
     *
     * @param BootstrapInterface         $bootstrap            Platform-specific bootstrap configuration
     * @param array<string, null|string> $syntheticDefinitions Service IDs to declare as synthetic (injected post-compile)
     * @param null|string                $projectRoot          Base path for service discovery (the directory that holds src/)
     * @param null|string                $namespace            PSR-4 prefix of {$projectRoot}/src; read from its composer.json when null
     *
     * @return SymfonyContainerInterface the compiled container (resolve services through it; do not configure it)
     */
    public function build(
        BootstrapInterface $bootstrap,
        array $syntheticDefinitions = [],
        ?string $projectRoot = null,
        ?string $namespace = null,
    ): SymfonyContainerInterface {
        $container = new ContainerBuilder();

        // The container is not dumped to a cache file, so the file resources
        // that discovery would track are never read: skip collecting them.
        $container->setResourceTracking(false);

        // Enable lazy services: definitions marked lazy (via #[Lazy] or setLazy)
        // are handed out as ghost proxies and built only on first use. No-op for
        // non-lazy definitions, so this is free unless a service opts in.
        $container->setProxyInstantiator(new LazyServiceInstantiator());

        $this->registerSyntheticDefinitions($container, $syntheticDefinitions);

        $facades = [];

        if ($projectRoot !== null) {
            $facades = ServiceDiscovery::register(
                $container,
                $projectRoot,
                $namespace ?? ServiceDiscovery::namespaceFromComposer($projectRoot),
            );
        }

        $bootstrap->configure($container);
        $facades = [...$facades, ...FrameworkDefaults::register($container)];

        KernelPasses::register($container, $facades);

        $container->compile();

        foreach ($this->synthetics as $id => $instance) {
            $container->set($id, $instance);
        }

        AbstractFacade::setFacadeContainer($container);

        // Model events are delivered by the container's own dispatcher, set
        // on the product's slot after the compile and before any module boots.
        // The alias by type is private (EventDispatcherRegistrar keeps the
        // dispatcher the one public entry), so the public service id is read
        // through the registrar's constant and checked by type.
        if ($container->has(EventDispatcherRegistrar::SERVICE_ID)) {
            $dispatcher = $container->get(EventDispatcherRegistrar::SERVICE_ID);

            if ($dispatcher instanceof EventDispatcherInterface) {
                $this->modelSlot::setEventDispatcher($dispatcher);
            }
        }

        $this->container = $container;
        $this->built = true;

        return $container;
    }

    /**
     * Boot all modules after container is compiled and synthetics injected.
     *
     * @param ModuleInterface[] $modules Modules in dependency order
     */
    public function bootModules(array $modules): void
    {
        foreach ($modules as $module) {
            try {
                $module->boot();
            } catch (Throwable $e) {
                $this->failurePolicy->handle($module, $e);
            }
        }
    }

    /**
     * Register a synthetic instance to be injected after container compile.
     *
     * Must be called before {@see self::build()} — synthetics are injected
     * during build's post-compile step, so registering one afterwards would
     * never reach the container.
     *
     * @throws MiddagLifecycleViolationException if called after the container is built
     */
    public function addSynthetic(string $serviceId, object $instance): void
    {
        if ($this->built) {
            throw new MiddagLifecycleViolationException(sprintf(
                'Cannot register synthetic "%s" after the container is built; addSynthetic() must run before build().',
                $serviceId,
            ));
        }

        $this->synthetics[$serviceId] = $instance;
    }

    /**
     * The container the last {@see self::build()} returned, or null before a build or after {@see self::reset()}.
     */
    public function getContainer(): ?SymfonyContainerInterface
    {
        return $this->container;
    }

    /**
     * Discard the built container, then clear and unbind the default facade
     * slot: its cached and swapped instances go with the container.
     */
    public function reset(): void
    {
        InertiaFactory::bindRequestStack(null);

        // Unset the slot only when it still holds this container's dispatcher.
        if ($this->container?->has(EventDispatcherRegistrar::SERVICE_ID) === true
            && $this->modelSlot::getEventDispatcher() === $this->container->get(EventDispatcherRegistrar::SERVICE_ID)) {
            $this->modelSlot::unsetEventDispatcher();
        }

        $this->container = null;
        $this->synthetics = [];
        $this->built = false;
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
    }

    /**
     * @param array<string, null|string> $definitions Service ID => class (null = same as ID)
     */
    private function registerSyntheticDefinitions(ContainerBuilder $container, array $definitions): void
    {
        $container->register(ContainerInterface::class)
            ->setSynthetic(true)
            ->setPublic(true);

        foreach ($definitions as $serviceId => $class) {
            $def = $container->register($serviceId);
            $def->setSynthetic(true);
            $def->setPublic(true);

            if ($class !== null && $class !== $serviceId) {
                $def->setClass($class);
            }
        }
    }
}
