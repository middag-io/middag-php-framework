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

use LogicException;
use Middag\Framework\Kernel\Contract\ModuleInterface;
use Middag\Framework\Kernel\Contract\ModuleLoaderInterface;
use Middag\Framework\Kernel\StartErrors;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The module loader of a component that has no module directory: a closed list
 * of {@see AbstractModule} classes, as `Kernel::registerBundles()` returns a
 * closed list of bundles (FW-025, Modules).
 *
 * {@see self::load()} validates the list, builds each module with no
 * constructor argument and orders them by a stable topological sort over
 * `getDependencies()` (ties keep the order of the list). A module whose
 * isEnabled() is false, or that depends on such a module, is not enabled.
 * {@see self::applyTo()} composes the enabled modules on the component's
 * builder, following FW-022, Component composition: the extension is
 * registered and loaded with no configuration, then `build()` runs, and the
 * enabled classes are written to {@see self::ENABLED_PARAMETER}. `register()`
 * and `boot()` run after the compile, in the order {@see self::applyTo()}
 * returns, or {@see self::modulesOf()} on a boot from the dumped container.
 *
 * No directory is scanned.
 *
 * @api
 */
final class ModuleLoader implements ModuleLoaderInterface
{
    /**
     * The container parameter that {@see self::applyTo()} writes: the classes
     * of the enabled modules in dependency order, read back on a boot from the
     * dumped container with {@see self::modulesOf()}.
     */
    public const string ENABLED_PARAMETER = 'middag.modules';

    /** The lowest priority of a module compiler pass in `TYPE_BEFORE_OPTIMIZATION` (FW-022). */
    public const int MODULE_PASS_MIN_PRIORITY = 11;

    /** The highest priority of a module compiler pass in `TYPE_BEFORE_OPTIMIZATION` (FW-022). */
    public const int MODULE_PASS_MAX_PRIORITY = 99;

    private const array PASS_TYPES = [
        PassConfig::TYPE_BEFORE_OPTIMIZATION,
        PassConfig::TYPE_OPTIMIZE,
        PassConfig::TYPE_BEFORE_REMOVING,
        PassConfig::TYPE_REMOVE,
        PassConfig::TYPE_AFTER_REMOVING,
    ];

    /** @var null|list<AbstractModule> modules in dependency order, once loaded */
    private ?array $ordered = null;

    /** @var array<string, string> */
    private array $off = [];

    private bool $compiled = false;

    /**
     * @param list<class-string<AbstractModule>> $modules
     */
    public function __construct(private readonly array $modules) {}

    /**
     * Validate, instantiate and order the modules. Idempotent.
     *
     * @throws LogicException for a class that does not exist, is abstract or does not extend AbstractModule, a duplicate,
     *                        a missing dependency or a dependency cycle
     */
    public function load(): void
    {
        $errors = new StartErrors();
        $this->collect($errors);
        $errors->stop();
    }

    /**
     * {@see self::load()} that keeps every error in place of throwing them.
     *
     * @internal
     */
    public function collect(StartErrors $errors): void
    {
        if (null !== $this->ordered) {
            return;
        }

        $byName = [];
        $seen = [];

        foreach ($this->modules as $class) {
            if (!class_exists($class)) {
                $errors->add(new LogicException(sprintf('The module "%s" is not a class.', $class)));

                continue;
            }

            $reflection = new ReflectionClass($class);

            if ($reflection->isAbstract() || !$reflection->isSubclassOf(AbstractModule::class)) {
                $errors->add(new LogicException(sprintf('The module "%s" must be a concrete class that extends %s.', $class, AbstractModule::class)));

                continue;
            }

            if (isset($seen[$class])) {
                $errors->add(new LogicException(sprintf('The module "%s" is listed twice.', $class)));

                continue;
            }

            $seen[$class] = true;

            /** @var AbstractModule $module */
            $module = new $class();
            $name = self::nameOf($module);

            if (isset($byName[$name])) {
                $errors->add(new LogicException(sprintf('The modules "%s" and "%s" share the name "%s".', $byName[$name]::class, $class, $name)));

                continue;
            }

            $byName[$name] = $module;
        }

        $missing = false;

        foreach ($byName as $name => $module) {
            foreach ($module->getDependencies() as $dependency) {
                if (!isset($byName[$dependency])) {
                    $errors->add(new LogicException(sprintf('The module "%s" depends on "%s", which no listed module provides.', $name, $dependency)));
                    $missing = true;
                }
            }
        }

        if (!$missing && \count($byName) === \count($this->modules)) {
            $this->ordered = $errors->attempt(fn (): array => $this->sort($byName));
        }
    }

    /**
     * @return array<int, array{class: string, slug: string, group: string, priority: int, hidden: bool}>
     */
    public function getDefinitions(): array
    {
        $this->load();
        $rows = [];

        foreach ($this->ordered ?? [] as $position => $module) {
            $rows[] = [
                'class' => $module::class,
                'slug' => self::nameOf($module),
                'group' => 'standalone',
                'priority' => $position,
                'hidden' => false,
            ];
        }

        return $rows;
    }

    /**
     * The enabled modules in dependency order, without composing them: a
     * module whose isEnabled() is false is skipped, and so is a module that
     * depends on a skipped one, as a missing dependency would be.
     *
     * @return list<AbstractModule>
     */
    public function enabled(): array
    {
        return $this->separate()[0];
    }

    /**
     * The modules that {@see self::applyTo()} did not compose, by name, each with
     * the reason: the one that the module gives ({@see AbstractModule::whyDisabled()}),
     * or the module that it needs and that is off too. Empty before `applyTo()`, and
     * so in a start from the dumped container: who writes it to the log writes it
     * once for each compile.
     *
     * @return array<string, string>
     */
    public function off(): array
    {
        return $this->off;
    }

    /**
     * Whether this start compiled the container, and did not load it from the disk.
     */
    public function compiled(): bool
    {
        return $this->compiled;
    }

    /**
     * Compose the enabled modules ({@see self::enabled()}) on the builder:
     * register the extension, load it with no configuration when none was
     * given, then call `build()`.
     *
     * A compiler pass that `build()` adds must run in `TYPE_BEFORE_OPTIMIZATION`
     * at a priority from {@see self::MODULE_PASS_MIN_PRIORITY} to
     * {@see self::MODULE_PASS_MAX_PRIORITY} (FW-022), so it cannot run after
     * the passes of the framework that read or check what it tags.
     *
     * @return list<AbstractModule> the enabled modules in dependency order
     *
     * @throws LogicException for a hook register listed by two enabled modules, or twice by one,
     *                        or a module compiler pass outside the window of FW-022
     */
    public function applyTo(ContainerBuilder $container): array
    {
        $this->compiled = true;
        [$enabled, $off] = $this->separate();
        $this->assertUniqueHooks($enabled);
        $this->off = array_map(static fn (array $one): string => $one[1] === [] ? $one[0]->whyDisabled() : sprintf('it needs "%s", which is off', implode('", "', $one[1])), $off);

        foreach ($enabled as $module) {
            $extension = $module->getContainerExtension();

            if (null !== $extension) {
                $container->registerExtension($extension);

                if ([] === $container->getExtensionConfig($extension->getAlias())) {
                    $container->loadFromExtension($extension->getAlias(), []);
                }
            }

            $before = $this->passes($container);
            $module->build($container);
            $this->assertPassWindow($module, $before, $this->passes($container));
        }

        $container->setParameter(self::ENABLED_PARAMETER, array_map(static fn (AbstractModule $module): string => $module::class, $enabled));

        return $enabled;
    }

    /**
     * The loaded modules of the given classes, in the given order, without
     * composing them: a boot from the dumped container reads the enabled
     * modules from {@see self::ENABLED_PARAMETER} and calls no `build()`.
     *
     * @param array<mixed> $classes
     *
     * @return list<AbstractModule>
     *
     * @throws LogicException for a class that is not a listed module
     */
    public function modulesOf(array $classes): array
    {
        $this->load();
        $byClass = [];

        foreach ($this->ordered ?? [] as $module) {
            $byClass[$module::class] = $module;
        }

        $modules = [];

        foreach ($classes as $class) {
            if (!\is_string($class) || !isset($byClass[$class])) {
                throw new LogicException(sprintf('The container names the module "%s", which is not listed; clear the cache directory.', \is_string($class) ? $class : get_debug_type($class)));
            }

            $modules[] = $byClass[$class];
        }

        return $modules;
    }

    /**
     * The module name, or the kebab-case short class name when it is empty:
     * the name the dependencies of another module write.
     *
     * @internal
     */
    public static function nameOf(ModuleInterface $module): string
    {
        $name = $module->getName();

        if ('' !== $name) {
            return $name;
        }

        $short = (new ReflectionClass($module))->getShortName();

        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $short));
    }

    /**
     * @return array{list<AbstractModule>, array<string, array{AbstractModule, list<string>}>} the enabled modules in dependency order;
     *                                                                                         and by name each other one, with the modules it needs that are off
     */
    private function separate(): array
    {
        $this->load();
        $enabled = [];
        $off = [];

        foreach ($this->ordered ?? [] as $module) {
            $missing = array_values(array_intersect($module->getDependencies(), array_keys($off)));

            if ($missing === [] && $module->isEnabled()) {
                $enabled[] = $module;
            } else {
                $off[self::nameOf($module)] = [$module, $missing];
            }
        }

        return [$enabled, $off];
    }

    /**
     * Refuse a hook register that two enabled modules list, or one module
     * lists twice: each module runs its own list at boot, so the register
     * would run more than once.
     *
     * @param list<AbstractModule> $modules
     */
    private function assertUniqueHooks(array $modules): void
    {
        $owners = [];

        foreach ($modules as $module) {
            $hooks = (new ReflectionClass($module))->getConstant('HOOKS');

            foreach (\is_array($hooks) ? $hooks : [] as $hook) {
                if (!\is_string($hook)) {
                    continue;
                }

                if (isset($owners[$hook])) {
                    throw new LogicException(sprintf('The hook register %s is listed by the modules %s and %s; list it in one module, once.', $hook, $owners[$hook], $module::class));
                }

                $owners[$hook] = $module::class;
            }
        }
    }

    /**
     * The compiler passes of the builder by object id: type and priority.
     *
     * @return array<int, array{0: string, 1: int}>
     */
    private function passes(ContainerBuilder $container): array
    {
        $config = $container->getCompilerPassConfig();
        $passes = [];

        foreach (self::PASS_TYPES as $type) {
            $byPriority = (new ReflectionProperty(PassConfig::class, $type . 'Passes'))->getValue($config);

            foreach (\is_array($byPriority) ? $byPriority : [] as $priority => $list) {
                foreach (\is_array($list) ? $list : [] as $pass) {
                    if (\is_object($pass)) {
                        $passes[spl_object_id($pass)] = [$type, (int) $priority];
                    }
                }
            }
        }

        return $passes;
    }

    /**
     * @param array<int, array{0: string, 1: int}> $before
     * @param array<int, array{0: string, 1: int}> $after
     */
    private function assertPassWindow(AbstractModule $module, array $before, array $after): void
    {
        foreach (array_diff_key($after, $before) as [$type, $priority]) {
            if (PassConfig::TYPE_BEFORE_OPTIMIZATION !== $type || $priority < self::MODULE_PASS_MIN_PRIORITY || $priority > self::MODULE_PASS_MAX_PRIORITY) {
                throw new LogicException(sprintf('The module %s adds a compiler pass in "%s" at priority %d; a module pass runs in "%s" at a priority from %d to %d (FW-022).', $module::class, $type, $priority, PassConfig::TYPE_BEFORE_OPTIMIZATION, self::MODULE_PASS_MIN_PRIORITY, self::MODULE_PASS_MAX_PRIORITY));
            }
        }
    }

    /**
     * Stable topological sort: a module comes after its dependencies; ties keep
     * the order of the list.
     *
     * @param array<string, AbstractModule> $byName
     *
     * @return list<AbstractModule>
     */
    private function sort(array $byName): array
    {
        $ordered = [];
        $state = [];

        $visit = static function (string $name, array $path) use (&$visit, &$ordered, &$state, $byName): void {
            if (($state[$name] ?? null) === 'done') {
                return;
            }

            if (($state[$name] ?? null) === 'visiting') {
                $cycle = [...\array_slice($path, (int) array_search($name, $path, true)), $name];

                throw new LogicException(sprintf('The modules have a dependency cycle: %s.', implode(' -> ', $cycle)));
            }

            $state[$name] = 'visiting';

            foreach ($byName[$name]->getDependencies() as $dependency) {
                $visit($dependency, [...$path, $name]);
            }

            $state[$name] = 'done';
            $ordered[] = $byName[$name];
        };

        foreach (array_keys($byName) as $name) {
            $visit($name, []);
        }

        return $ordered;
    }
}
