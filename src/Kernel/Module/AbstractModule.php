<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Module;

use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Contract\HookRegisterInterface;
use Middag\Framework\Kernel\Contract\ModuleInterface;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ContainerInterface as SymfonyContainerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * Minimal base class for framework modules.
 *
 * A module composes on the product's `ContainerBuilder`, as a Symfony bundle
 * does (FW-022, Product composition): before the compile the module loader
 * registers {@see self::getContainerExtension()}, loads it with no
 * configuration and calls {@see self::build()}; after the compile it calls
 * {@see self::register()} and {@see self::boot()}.
 *
 * A module does not scan its directory. Its classes become services through
 * the one discovery of the composition ({@see self::getPath()} names the
 * directory), its routes come from the controllers that discovery tags, and
 * its hooks are the services tagged `middag.hook_register` that it owns, the
 * deepest enabled module namespace that contains them, which
 * {@see self::registerHooks()} runs at boot.
 *
 * Defaults: getName() and getLabel() both return MODULE_IDNUMBER; getVersion()
 * returns VERSION ('1.0.0'); getDependencies() returns REQUIRES; isAvailable()
 * delegates to isEnabled() (true); boot() runs registerHooks(). Override the
 * constants and methods as needed.
 *
 * @api
 */
abstract class AbstractModule implements ModuleInterface
{
    /** Unique slug identifier for this module. */
    protected const MODULE_IDNUMBER = '';

    /** Module slugs this module depends on. @var string[] */
    protected const REQUIRES = [];

    /** Human-readable version string. */
    protected const VERSION = '1.0.0';

    protected ?ContainerInterface $container = null;

    public function getName(): string
    {
        return static::MODULE_IDNUMBER;
    }

    public function getLabel(): string
    {
        return static::MODULE_IDNUMBER;
    }

    public function getVersion(): string
    {
        return static::VERSION;
    }

    /** @return string[] */
    public function getDependencies(): array
    {
        return static::REQUIRES;
    }

    /**
     * The container extension of the module, as `Bundle::getContainerExtension()`:
     * registered and loaded with no configuration before the compile. Null by default.
     */
    public function getContainerExtension(): ?ExtensionInterface
    {
        return null;
    }

    /**
     * Add compiler passes and autoconfiguration to the product's builder, as
     * `Bundle::build()`. A pass that tags services for a framework pass uses a
     * priority from 11 to 99 in `TYPE_BEFORE_OPTIMIZATION` (FW-022). Empty by default.
     */
    public function build(ContainerBuilder $container): void {}

    /**
     * The directory of the module class, the resource the composition's one
     * discovery reads for this module, as `Bundle::getPath()`.
     */
    public function getPath(): string
    {
        $file = (new ReflectionClass(static::class))->getFileName();

        return false !== $file ? \dirname($file) : '';
    }

    public function register(ContainerInterface $container): void
    {
        $this->container = $container;
    }

    public function boot(): void
    {
        $this->registerHooks();
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function isAvailable(): bool
    {
        return $this->isEnabled();
    }

    /**
     * Run the hooks of this module: the services tagged `middag.hook_register`,
     * read from the hook locator of the container
     * ({@see KernelPasses::HOOK_REGISTER_LOCATOR}), that this module owns. A
     * hook belongs to the enabled module with the deepest namespace that
     * contains its class; the enabled modules are those of the container
     * parameter {@see ModuleLoader::ENABLED_PARAMETER} (ties go to the first),
     * or this module alone when the container has no such parameter. So a
     * module never runs the hooks of a module below it, and each hook runs
     * once per boot. A container without the locator has no hooks to run.
     */
    public function registerHooks(): void
    {
        $locator = $this->container?->has(KernelPasses::HOOK_REGISTER_LOCATOR) === true
            ? $this->container->get(KernelPasses::HOOK_REGISTER_LOCATOR)
            : null;

        if (!$locator instanceof ServiceProviderInterface) {
            return;
        }

        $modules = $this->enabledModules();

        foreach (array_keys($locator->getProvidedServices()) as $id) {
            if (self::ownerOf($id, $modules) !== static::class) {
                continue;
            }

            $hook = $locator->get($id);

            if ($hook instanceof HookRegisterInterface) {
                $hook->register();
            }
        }
    }

    /**
     * @return list<string> the classes of the enabled modules, in order
     */
    private function enabledModules(): array
    {
        $container = $this->container;

        if ($container instanceof SymfonyContainerInterface && $container->hasParameter(ModuleLoader::ENABLED_PARAMETER)) {
            $modules = array_values(array_filter((array) $container->getParameter(ModuleLoader::ENABLED_PARAMETER), \is_string(...)));

            if (\in_array(static::class, $modules, true)) {
                return $modules;
            }
        }

        return [static::class];
    }

    /**
     * The module with the deepest namespace that contains the class; the first
     * one on a tie, null when none does.
     *
     * @param list<string> $modules
     */
    private static function ownerOf(string $class, array $modules): ?string
    {
        $owner = null;
        $depth = -1;

        foreach ($modules as $module) {
            $position = strrpos($module, '\\');
            $prefix = false === $position ? '' : substr($module, 0, $position + 1);

            if (str_starts_with($class, $prefix) && \strlen($prefix) > $depth) {
                $owner = $module;
                $depth = \strlen($prefix);
            }
        }

        return $owner;
    }
}
