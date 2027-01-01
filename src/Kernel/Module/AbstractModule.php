<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Module;

use LogicException;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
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
 * A module composes on the component's `ContainerBuilder`, as a Symfony bundle
 * does (FW-022, Component composition): before the compile the module loader
 * registers {@see self::getContainerExtension()}, loads it with no
 * configuration and calls {@see self::build()}; after the compile it calls
 * {@see self::register()} and {@see self::boot()}.
 *
 * A module does not scan its directory. Its classes become services through
 * the one discovery of the composition ({@see self::getPath()} names the
 * directory), its routes come from the controllers that discovery tags, and
 * its hooks are the hook registers it lists in {@see self::HOOKS}, services
 * tagged `middag.hook_register`, which {@see self::registerHooks()} runs at
 * boot.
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

    /**
     * The hook registers of this module, run by {@see self::registerHooks()}.
     *
     * @var list<class-string<HookRegisterInterface>>
     */
    protected const HOOKS = [];

    protected ?ContainerInterface $container = null;

    private bool $hooksRegistered = false;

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
     * Add compiler passes and autoconfiguration to the component's builder, as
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

    /**
     * Why the module is off, for who reads the log: what is missing, or which
     * setting turns it on. Asked only when {@see self::isEnabled()} is false, once,
     * when the container is compiled. It never holds a secret, or the value of a
     * setting.
     */
    public function whyDisabled(): string
    {
        return 'its isEnabled() answers false';
    }

    public function isAvailable(): bool
    {
        return $this->isEnabled();
    }

    /**
     * Run the hook registers this module lists in {@see self::HOOKS}, once per
     * boot: each is read from the hook locator of the container
     * ({@see KernelPasses::HOOK_REGISTER_LOCATOR}) and receives the container's
     * {@see HookManagerInterface}. A register of another module never runs
     * here, whatever its namespace. A module with no hooks reads nothing.
     *
     * @throws LogicException when a listed class is not a hook register service of the container, or the container has no hook manager
     */
    public function registerHooks(): void
    {
        if ($this->hooksRegistered || [] === static::HOOKS) {
            return;
        }

        $container = $this->container
            ?? throw new LogicException(sprintf('The module %s runs its hooks before register() gave it a container.', static::class));
        $locator = $container->has(KernelPasses::HOOK_REGISTER_LOCATOR) ? $container->get(KernelPasses::HOOK_REGISTER_LOCATOR) : null;
        $hooks = $container->has(HookManagerInterface::class) ? $container->get(HookManagerInterface::class) : null;

        if (!$hooks instanceof HookManagerInterface) {
            throw new LogicException(sprintf('The module %s lists hook registers, but the container binds no %s.', static::class, HookManagerInterface::class));
        }

        $registers = [];

        foreach (static::HOOKS as $class) {
            $register = $locator instanceof ServiceProviderInterface && $locator->has($class) ? $locator->get($class) : null;

            if (!$register instanceof HookRegisterInterface) {
                throw new LogicException(sprintf('The module %s lists the hook register %s, which is not a %s service of the container (tag "%s").', static::class, $class, HookRegisterInterface::class, KernelPasses::HOOK_REGISTER_TAG));
            }

            $registers[] = $register;
        }

        $this->hooksRegistered = true;

        foreach ($registers as $register) {
            $register->register($hooks);
        }
    }
}
