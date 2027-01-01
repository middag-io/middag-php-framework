<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel;

use Closure;
use LogicException;
use Middag\Framework\Exception\MiddagLifecycleViolationException;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Inertia\InertiaFactory;
use Middag\Framework\Kernel\Bootstrap\BootRethrowFailurePolicy;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Contract\BootFailurePolicyInterface;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Kernel\Contract\ModuleInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Facade\FacadeSwapPass;
use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\Framework\Kernel\Module\ModuleLoader;
use Middag\Framework\Logging\ErrorLogFallbackLogger;
use Middag\Framework\Logging\FailSafeLogger;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\OwnsModelSlot;
use Middag\Framework\Shared\Util\Environment;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Config\ConfigCache;
use Symfony\Component\Config\ConfigCacheInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface as SymfonyContainerInterface;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\LazyProxy\Instantiator\LazyServiceInstantiator;
use Symfony\Component\DependencyInjection\LazyProxy\PhpDumper\LazyServiceDumper;
use Symfony\Component\HttpFoundation\RequestStack;
use Throwable;

/**
 * DI container orchestration engine.
 *
 * Builds the Symfony DI container through a multi-phase process:
 * 1. Register synthetic service placeholders.
 * 2. Discover the component's services with {@see ServiceDiscovery}.
 * 3. Configure via platform-specific BootstrapInterface (its definitions win).
 * 4. Register the guarded {@see FrameworkDefaults} and the framework passes.
 * 5. Compile the container (freeze the dependency graph).
 * 6. Inject synthetic instances (platform globals available only at runtime).
 * 7. Wire facades via {@see AbstractFacade::setFacadeContainer()}.
 *
 * Phases 1-7 run inside {@see self::build()}. Booting modules is a separate
 * step: {@see self::registerModules()} runs each {@see ModuleInterface::register()},
 * and {@see self::bootModules()} each {@see ModuleInterface::boot()}, both
 * under the configured {@see BootFailurePolicyInterface}.
 *
 * Adapters configure this factory for platform-specific needs;
 * a standalone host builds its container directly through {@see self::build()},
 * {@see self::registerModules()} and {@see self::bootModules()}. This is the supported boot entry point.
 *
 * {@see self::build()} and {@see self::getContainer()} promise Symfony's
 * `ContainerInterface`. Services are private by default; only host entries,
 * facade accessors, controllers and synthetic services are public. With a
 * cache directory the compiled container is dumped with `PhpDumper` into a
 * `ConfigCache` keyed by the environment and the debug flag, and later boots
 * load the dumped class without compiling; without one, the compiled
 * `ContainerBuilder` is returned. A caller must not rely on builder-only
 * methods (definitions, tags, compiler passes). Configure the graph in
 * {@see BootstrapInterface::configure()}, which receives the builder.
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

    /** @var class-string<AbstractFacade> The facade base whose slot {@see self::build()} bound. */
    private string $facadeBase = AbstractFacade::class;

    /** @var list<class-string> What production left out in the compile of this build. */
    private array $leftOut = [];

    private readonly BootFailurePolicyInterface $failurePolicy;

    /**
     * @param null|BootFailurePolicyInterface $failurePolicy  the policy for a module that fails to register or to boot;
     *                                                        null stops the start, whoever wrote the module
     * @param class-string<Model>             $modelSlot      the Model slot of the plugin: its `PluginModel` (a class that
     *                                                        uses {@see OwnsModelSlot}), whose event dispatcher
     *                                                        {@see self::build()} sets; the default is the standalone
     *                                                        slot of `Model` itself
     * @param null|string                     $cacheDirectory a writable directory for the dumped container; null compiles on
     *                                                        every boot and dumps nothing
     * @param bool                            $debug          with a cache directory: track resources, so the dump refreshes
     *                                                        when a source file changes; without debug the dump is trusted
     *                                                        until it is cleared
     * @param null|string                     $version        the version of the application. With a cache directory, each one has
     *                                                        its own file, so an update never starts from the container of the
     *                                                        version before; null keeps one file for all of them
     */
    public function __construct(
        ?BootFailurePolicyInterface $failurePolicy = null,
        private readonly string $modelSlot = Model::class,
        private readonly ?string $cacheDirectory = null,
        private readonly bool $debug = false,
        private readonly ?string $version = null,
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
     * @param null|string                $projectRoot          Base path for service discovery (the directory that holds the source directory)
     * @param null|string                $namespace            PSR-4 prefix of the source directory; read from its composer.json when null
     * @param string                     $sourceDirectory      the directory under $projectRoot that discovery reads (`classes` on a Moodle plugin)
     * @param null|class-string          $facadeBase           the component's facade base, whose slot is bound here and cleared by
     *                                                         reset(); null is the default slot, for the standalone runtime only
     *
     * @return SymfonyContainerInterface the compiled container (resolve services through it; do not configure it)
     *
     * @throws MiddagLifecycleViolationException when the container is already built and reset() was not called
     * @throws LogicException                    when the slot of the facade base is not the base itself, or, with a
     *                                           facade base, when a facade class reaching the compile (`HookFacade`
     *                                           without a subclass included) is on another slot: the default one or
     *                                           another component's
     */
    public function build(
        BootstrapInterface $bootstrap,
        array $syntheticDefinitions = [],
        ?string $projectRoot = null,
        ?string $namespace = null,
        string $sourceDirectory = 'src',
        ?string $facadeBase = null,
    ): SymfonyContainerInterface {
        if ($this->built) {
            throw new MiddagLifecycleViolationException('The container is already built; call reset() before a second build().');
        }

        $base = $facadeBase === null ? AbstractFacade::class : $this->checkFacadeBase($facadeBase);
        $classBase = $this->cacheClassBase($bootstrap, $base, $projectRoot, $namespace, $sourceDirectory);
        $cache = $this->cacheDirectory !== null ? new ConfigCache($this->cacheFile($classBase), $this->debug) : null;
        $container = $cache?->isFresh() === true
            ? $this->loadDumped($cache->getPath())
            : $this->compile($cache, $classBase, $base, $bootstrap, $syntheticDefinitions, $projectRoot, $namespace, $sourceDirectory);

        // The base is recorded only once its compile succeeded: reset() then
        // clears only a slot this build bound.
        $this->facadeBase = $base;

        foreach ($this->synthetics as $id => $instance) {
            $container->set($id, $instance);
        }

        $this->facadeBase::setFacadeContainer($container);

        // Model events are delivered by the container's own dispatcher, set
        // on the plugin's slot after the compile and before any module boots.
        // The alias by type is private, so the registrar reads the public id.
        if ($container->has(EventDispatcherRegistrar::SERVICE_ID)) {
            $this->modelSlot::setEventDispatcher(EventDispatcherRegistrar::resolve($container));
        }

        $this->container = $container;
        $this->built = true;
        $this->logLeftOut($container);

        return $container;
    }

    /**
     * Run `register()` of each module, under the policy for a module that
     * fails. When the policy isolates the module, it and the modules that
     * depend on it are left out of the answer, and so are never booted.
     *
     * @param list<ModuleInterface> $modules   modules in dependency order
     * @param ContainerInterface    $container what each module receives
     *
     * @return list<ModuleInterface> the modules that registered, to hand to {@see self::bootModules()}
     *
     * @throws Throwable when the policy stops the start
     */
    public function registerModules(array $modules, ContainerInterface $container): array
    {
        return $this->runModules($modules, $container, static fn (ModuleInterface $module) => $module->register($container));
    }

    /**
     * Boot all modules after container is compiled and synthetics injected.
     * A module that depends on one that failed, and that the policy isolated,
     * is not booted: an error line of the log names the two.
     *
     * @param ModuleInterface[] $modules Modules in dependency order
     *
     * @throws Throwable when the policy stops the start
     */
    public function bootModules(array $modules): void
    {
        $this->runModules($modules, $this->container, static fn (ModuleInterface $module) => $module->boot());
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
        // Unbind the Inertia request stack only when it is this container's.
        if ($this->container?->initialized(HttpKernelFactory::REQUEST_STACK_ID) === true) {
            $stack = $this->container->get(HttpKernelFactory::REQUEST_STACK_ID);

            if ($stack instanceof RequestStack && InertiaFactory::isBound($stack)) {
                InertiaFactory::bindRequestStack(null);
            }
        }

        // Unset the slot only when it still holds this container's dispatcher.
        if ($this->container?->has(EventDispatcherRegistrar::SERVICE_ID) === true
            && $this->modelSlot::getEventDispatcher() === EventDispatcherRegistrar::resolve($this->container)) {
            $this->modelSlot::unsetEventDispatcher();
        }

        $this->container = null;
        $this->synthetics = [];
        $this->built = false;
        $this->facadeBase::clearResolvedInstances();
        $this->facadeBase::setFacadeContainer(null);
        $this->facadeBase = AbstractFacade::class;
    }

    /**
     * @return class-string<AbstractFacade>
     *
     * @throws LogicException when the base is not a facade class whose slot is the base itself
     */
    private function checkFacadeBase(string $facadeBase): string
    {
        if (!is_a($facadeBase, AbstractFacade::class, true) || AbstractFacade::slotOf($facadeBase) !== $facadeBase) {
            throw new LogicException(sprintf(
                'The facade base [%s] must extend %s and declare its own facadeSlot(), which returns the base itself%s.',
                $facadeBase,
                AbstractFacade::class,
                is_a($facadeBase, AbstractFacade::class, true) ? '; its slot is [' . AbstractFacade::slotOf($facadeBase) . ']' : '',
            ));
        }

        return $facadeBase;
    }

    /**
     * The path of the dumped container: one file per environment, debug flag,
     * bootstrap (class and platform), facade base and discovery scope, so a
     * `dev` and a `prod` container, or two bootstraps sharing a cache
     * directory, never share a file.
     */
    private function cacheFile(string $classBase): string
    {
        return sprintf('%s/%s.php', rtrim((string) $this->cacheDirectory, '/'), $classBase);
    }

    /**
     * Compile the container, and dump it when there is a cache.
     *
     * @param class-string<AbstractFacade> $facadeBase
     * @param array<string, null|string>   $syntheticDefinitions
     */
    private function compile(
        ?ConfigCacheInterface $cache,
        string $classBase,
        string $facadeBase,
        BootstrapInterface $bootstrap,
        array $syntheticDefinitions,
        ?string $projectRoot,
        ?string $namespace,
        string $sourceDirectory,
    ): SymfonyContainerInterface {
        $container = new ContainerBuilder();

        // Resources are only useful to a cache that refreshes in debug: skip
        // collecting them otherwise.
        $container->setResourceTracking($cache instanceof ConfigCacheInterface && $this->debug);

        // Enable lazy services: definitions marked lazy (via #[Lazy] or setLazy)
        // are handed out as ghost proxies and built only on first use. No-op for
        // non-lazy definitions, so this is free unless a service opts in.
        $container->setProxyInstantiator(new LazyServiceInstantiator());

        // In debug, an edit of the bootstrap (the main source of definitions)
        // refreshes the cache, as Symfony's kernel tracks itself.
        if ($container->isTrackingResources()) {
            $container->addObjectResource($bootstrap);
        }

        $this->registerSyntheticDefinitions($container, $syntheticDefinitions);

        $facades = [];

        if ($projectRoot !== null) {
            $facades = ServiceDiscovery::register(
                $container,
                $projectRoot,
                $namespace ?? ServiceDiscovery::namespaceFromComposer($projectRoot, $sourceDirectory),
                sourceDirectory: $sourceDirectory,
            );
        }

        $bootstrap->configure($container);

        // The dump key carries the debug flag: a bootstrap that leaves
        // kernel.debug unset gets the factory's flag, so the two agree.
        if (!$container->hasParameter('kernel.debug')) {
            $container->setParameter('kernel.debug', $this->debug);
        }

        $facades = [...$facades, ...FrameworkDefaults::register($container, $facades, $facadeBase === AbstractFacade::class)];

        if ($facadeBase !== AbstractFacade::class) {
            // FacadeSwapPass refuses, at the compile, a facade on another slot.
            $container->setParameter(FacadeSwapPass::FACADE_BASE_PARAMETER, $facadeBase);
        }

        KernelPasses::register($container, $facades);

        $this->leftOut = ServiceDiscovery::leftOut($container);

        try {
            $container->compile();
        } catch (Throwable $throwable) {
            // Another pass may stop the compile first: what was already kept
            // is told with it.
            $errors = StartErrors::of($container);
            $errors->add($throwable);
            $errors->stop();
        }

        if (!$cache instanceof ConfigCacheInterface) {
            return $container;
        }

        // The dumped class carries a unique suffix, so a refreshed dump never
        // redeclares a class an earlier boot of this process loaded; the cache
        // file itself only names it.
        $class = $classBase . '_' . bin2hex(random_bytes(8));
        $dumper = new PhpDumper($container);
        // On PHP < 8.4 a lazy service gets a generated ghost class, appended to
        // the dumped file with no class_exists() guard. Its name is the short
        // service class plus a hash of (salt, class, proxy tags) only, so with
        // an empty salt every dump names the ghost of one class the same, and
        // a second container dumped in this process (a refreshed dump, or a
        // second plugin) fatals on redeclaring it. A guard would be sound in
        // a single process (the ghost body is generated from the reflection of
        // the one declared class), but it cannot be added from here: the
        // dumper writes the declaration itself. Salting with the container
        // class, as PhpDumper's own default proxy dumper does, makes each
        // ghost name as unique as the container's. On 8.4+ a lazy service of a
        // concrete class is a native lazy object and needs no class, but a lazy
        // service of an interface or one tagged `proxy` still gets a generated
        // proxy class, named with the same salt, so the salt matters there too.
        $dumper->setProxyDumper(new LazyServiceDumper($class));

        $code = $dumper->dump(['class' => $class, 'debug' => $this->debug]);
        $directory = dirname($cache->getPath());

        $this->writeAtomically($directory . '/' . $class . '.php', is_string($code) ? $code : '');
        $cache->write(sprintf("<?php\n\nreturn %s;\n", var_export($class, true)), $container->getResources());

        return $this->loadDumped($cache->getPath());
    }

    /**
     * @param ModuleInterface[]             $modules
     * @param Closure(ModuleInterface):void $step
     *
     * @return list<ModuleInterface> the modules whose step ran
     */
    private function runModules(array $modules, ?ContainerInterface $container, Closure $step): array
    {
        $ran = [];
        $off = [];

        foreach ($modules as $module) {
            $missing = array_values(array_intersect($module->getDependencies(), $off));

            if ($missing !== []) {
                $off[] = ModuleLoader::nameOf($module);
                self::loggerOf($container)->error('[boot] Module "{module}" was left off: it needs "{missing}", which failed.', ['module' => ModuleLoader::nameOf($module), 'missing' => implode('", "', $missing)]);

                continue;
            }

            try {
                $step($module);
                $ran[] = $module;
            } catch (Throwable $e) {
                $this->failurePolicy->handle($module, $e);
                $off[] = ModuleLoader::nameOf($module);
            }
        }

        return $ran;
    }

    /**
     * The logger of the container, or the error log of PHP. A line about the
     * start never stops it.
     */
    private static function loggerOf(?ContainerInterface $container): LoggerInterface
    {
        try {
            $logger = $container?->has(LoggerInterface::class) === true ? $container->get(LoggerInterface::class) : null;
        } catch (Throwable) {
            $logger = null;
        }

        return $logger instanceof LoggerInterface ? new FailSafeLogger($logger) : new ErrorLogFallbackLogger();
    }

    /**
     * One line that names what production left out, written by the build that
     * compiled: a later start from the dump repeats nothing. It is a warning,
     * the lowest level a production log keeps by default.
     */
    private function logLeftOut(SymfonyContainerInterface $container): void
    {
        $leftOut = $this->leftOut;
        $this->leftOut = [];

        if ($leftOut !== []) {
            self::loggerOf($container)->warning('[boot] Left out in production, by #[When] or #[WhenNot]: {classes}', ['classes' => implode(', ', $leftOut)]);
        }
    }

    /**
     * Load the dumped container a cache file names; no compile.
     */
    private function loadDumped(string $cacheFile): SymfonyContainerInterface
    {
        $class = require $cacheFile;

        if (!is_string($class) || preg_match('/^\w+$/', $class) !== 1) {
            throw new MiddagLifecycleViolationException(sprintf('The container cache file "%s" does not name a container class; clear the cache directory.', $cacheFile));
        }

        if (!class_exists($class, false)) {
            require dirname($cacheFile) . '/' . $class . '.php';
        }

        $container = new $class();

        if (!$container instanceof SymfonyContainerInterface) {
            throw new MiddagLifecycleViolationException(sprintf('The dumped class "%s" is not a container; clear the cache directory.', $class));
        }

        return $container;
    }

    private function writeAtomically(string $file, string $content): void
    {
        $directory = dirname($file);

        if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
            throw new MiddagLifecycleViolationException(sprintf('Cannot create the container cache directory "%s".', $directory));
        }

        $temporary = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (file_put_contents($temporary, $content) === false || !rename($temporary, $file)) {
            throw new MiddagLifecycleViolationException(sprintf('Cannot write the dumped container "%s".', $file));
        }
    }

    /**
     * The class name base of the dumped container: the environment, the debug
     * flag and a hash of the bootstrap (class and platform), the facade base
     * (the slot refusal runs only when the container compiles) and the
     * discovery scope (project root, namespace and source directory), and the
     * version of the application when there is one.
     */
    private function cacheClassBase(BootstrapInterface $bootstrap, string $facadeBase, ?string $projectRoot, ?string $namespace, string $sourceDirectory): string
    {
        $environment = preg_replace('/\W/', '', ucfirst(Environment::getEnvironment())) ?? 'Prod';
        $root = $projectRoot === null ? '' : (realpath($projectRoot) ?: $projectRoot);
        $scope = substr(hash('sha256', implode("\0", [$bootstrap::class, $bootstrap->platform(), $facadeBase, $root, $namespace ?? '', trim($sourceDirectory, '/'), ...($this->version === null ? [] : [$this->version])])), 0, 16);

        return 'MiddagContainer' . $environment . ($this->debug ? 'Debug' : '') . '_' . $scope;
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
