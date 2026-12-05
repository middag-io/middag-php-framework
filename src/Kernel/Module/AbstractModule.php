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
 * its hooks are the services tagged `middag.hook_register` under its
 * namespace, which {@see self::registerHooks()} runs at boot.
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
     * Run the hooks of this module: the services tagged `middag.hook_register`
     * whose class is under the module's namespace, read from the hook locator
     * of the container ({@see KernelPasses::HOOK_REGISTER_LOCATOR}). A
     * container without the locator has no hooks to run.
     */
    public function registerHooks(): void
    {
        $locator = $this->container?->has(KernelPasses::HOOK_REGISTER_LOCATOR) === true
            ? $this->container->get(KernelPasses::HOOK_REGISTER_LOCATOR)
            : null;

        if (!$locator instanceof ServiceProviderInterface) {
            return;
        }

        $prefix = (new ReflectionClass(static::class))->getNamespaceName() . '\\';

        foreach (array_keys($locator->getProvidedServices()) as $id) {
            if (!str_starts_with($id, $prefix)) {
                continue;
            }

            $hook = $locator->get($id);

            if ($hook instanceof HookRegisterInterface) {
                $hook->register();
            }
        }
    }
}
