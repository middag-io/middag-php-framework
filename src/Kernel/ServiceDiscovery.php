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

use InvalidArgumentException;
use Middag\Framework\Kernel\Contract\FacadeInterface;
use Middag\Framework\Logging\Attribute\LogChannel;
use Middag\Framework\Shared\Util\Environment;
use ReflectionAttribute;
use ReflectionClass;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\DependencyInjection\Attribute\WhenNot;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Contracts\Service\ServiceSubscriberInterface;

/**
 * Registers a component's classes as services, the way Symfony's resource
 * loader does: `FileLoader::registerClasses()` over one prototype definition,
 * with autowiring and autoconfiguration on.
 *
 * - Every class under the resource becomes a service, except the paths the
 *   `exclude` globs match and the classes marked with Symfony's `#[Exclude]`,
 *   or with a `#[When]`/`#[WhenNot]` that does not match the framework
 *   {@see Environment} (`dev`, `test` or `prod`). {@see self::leftOut()} names
 *   what production left out by that mark, for one line in the log.
 * - A project interface that exactly one discovered class implements is
 *   aliased to it; `#[AsAlias]` works as in Symfony.
 * - Symfony's `#[Lazy]`, `#[Autowire]`, `#[Target]`, `#[AsDecorator]` and the
 *   other DI attributes are read by Symfony's compiler passes.
 * - A class that cannot be autowired fails the compile with Symfony's message.
 *   Exclude it with `#[Exclude]` or with an `exclude` glob.
 * - Facade classes are not services: discovery collects them and returns the
 *   list, which the caller hands to `KernelPasses::register()`.
 * - When the project has `config/services.php`, it is loaded after discovery,
 *   so its explicit definitions win over discovered ones.
 *
 * Discovery runs before the host's own definitions: a definition registered
 * later for the same id replaces the discovered one, as in Symfony.
 *
 * Discovered services are private. Controllers become public through
 * Symfony's controller argument pass; a class that host code reads by id is
 * tagged `middag.host_entry` (for instance by the host's autoconfiguration
 * of its callback interfaces), which the `HostVisibilityPass` publishes.
 *
 * @api
 */
final class ServiceDiscovery
{
    /**
     * Globs, relative to the resource directory, that never become services.
     *
     * @var list<string>
     */
    public const array DEFAULT_EXCLUDE = [
        '{Entity,Dto,Domain/Model}',
        '**/{Entity,Dto,Domain/Model}',
    ];

    /** Tag on a discovered definition whose class declares `#[LogChannel]`. */
    public const string LOG_CHANNEL_TAG = 'middag.log_channel';

    /**
     * Discover the classes under `{$projectRoot}/{$sourceDirectory}`, then load
     * `{$projectRoot}/config/services.php` when it exists.
     *
     * @param string       $projectRoot     the directory that holds the source directory
     * @param string       $namespace       the PSR-4 prefix of the source directory, with or without the trailing `\`
     * @param list<string> $exclude         globs relative to the source directory
     * @param string       $sourceDirectory the directory under the project root that holds the classes (`classes` on a
     *                                      Moodle plugin); a relative name, never absolute and never with `..`
     *
     * @return list<class-string<FacadeInterface>> the facade classes found, for `KernelPasses::register()`
     *
     * @throws InvalidArgumentException when the source directory is absolute or has a `.` or `..` segment
     * @throws LogicException           when the source directory does not exist
     */
    public static function register(
        ContainerBuilder $container,
        string $projectRoot,
        string $namespace,
        array $exclude = self::DEFAULT_EXCLUDE,
        string $sourceDirectory = 'src',
    ): array {
        $projectRoot = rtrim($projectRoot, '/');
        $sourceDirectory = self::sourceDirectory($sourceDirectory);
        $resource = $projectRoot . '/' . $sourceDirectory;

        if (!is_dir($resource)) {
            throw new LogicException(sprintf('Service discovery needs a "%s/" directory under the project root "%s".', $sourceDirectory, $projectRoot));
        }

        $namespace = rtrim($namespace, '\\') . '\\';
        $loader = new PhpFileLoader($container, new FileLocator($projectRoot), Environment::getEnvironment());

        $container->registerForAutoconfiguration(ServiceSubscriberInterface::class)
            ->addTag('container.service_subscriber');

        $prototype = (new Definition())
            ->setAutowired(true)
            ->setAutoconfigured(true);

        $before = array_fill_keys(array_keys($container->getDefinitions()), true);

        $loader->registerClasses(
            $prototype,
            $namespace,
            $resource . '/',
            array_map(static fn (string $glob): string => $resource . '/' . $glob, $exclude),
        );
        $loader->registerAliasesForSinglyImplementedInterfaces();

        $facades = self::collect($container, $before);

        $servicesFile = $projectRoot . '/config/services.php';

        if (is_file($servicesFile)) {
            $loader->load($servicesFile);
        }

        return $facades;
    }

    /**
     * The classes that `#[When]` or `#[WhenNot]` kept out of a production
     * container, sorted by name: what serves only to develop or to test. Empty
     * in any other environment.
     *
     * Read it before the compile, which drops the marks. `ContainerFactory`
     * does it and writes one line in the log, once per compile; a host that
     * builds its own `ContainerBuilder` does the same.
     *
     * @return list<class-string>
     */
    public static function leftOut(ContainerBuilder $container): array
    {
        if (Environment::getEnvironment() !== Environment::ENV_PROD) {
            return [];
        }

        $leftOut = [];

        foreach ($container->getDefinitions() as $id => $definition) {
            $class = $definition->getClass() ?? $id;

            if (!$definition->hasTag('container.excluded') || !class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);

            foreach ([When::class, WhenNot::class] as $mark) {
                if ($reflection->getAttributes($mark, ReflectionAttribute::IS_INSTANCEOF) !== []) {
                    $leftOut[] = $class;

                    break;
                }
            }
        }

        sort($leftOut);

        return $leftOut;
    }

    /**
     * Read the PSR-4 prefix that `{$projectRoot}/composer.json` maps to the
     * source directory (`src/` by default).
     *
     * @throws InvalidArgumentException when the source directory is absolute or has a `.` or `..` segment
     * @throws LogicException           when the file has no such mapping
     */
    public static function namespaceFromComposer(string $projectRoot, string $sourceDirectory = 'src'): string
    {
        $sourceDirectory = self::sourceDirectory($sourceDirectory);
        $file = rtrim($projectRoot, '/') . '/composer.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $psr4 = is_array($data) ? ($data['autoload']['psr-4'] ?? []) : [];

        foreach (is_array($psr4) ? $psr4 : [] as $prefix => $paths) {
            foreach ((array) $paths as $path) {
                if (is_string($path) && trim($path, '/') === $sourceDirectory) {
                    return (string) $prefix;
                }
            }
        }

        throw new LogicException(sprintf(
            'Cannot find the namespace of "%1$s/%2$s": "%3$s" has no autoload.psr-4 entry for "%2$s/". Pass the namespace to ContainerFactory::build() ($namespace) or to ServiceDiscovery::register().',
            rtrim($projectRoot, '/'),
            $sourceDirectory,
            $file,
        ));
    }

    /**
     * The source directory, without surrounding slashes, checked to be a
     * relative name under the project root.
     *
     * @throws InvalidArgumentException when it is empty, absolute or has a `.` or `..` segment
     */
    private static function sourceDirectory(string $sourceDirectory): string
    {
        $trimmed = rtrim($sourceDirectory, '/');

        if ('' === $trimmed
            || str_starts_with($trimmed, '/')
            || str_starts_with($trimmed, '\\')
            || 1 === preg_match('#^[A-Za-z]:#', $trimmed)
            || str_contains($trimmed, '://')
            || array_intersect(['.', '..'], preg_split('#[/\\\]#', $trimmed) ?: []) !== []) {
            throw new InvalidArgumentException(sprintf('The source directory must be a relative directory under the project root, without "." or "..": got "%s".', $sourceDirectory));
        }

        return $trimmed;
    }

    /**
     * Take facade classes out of the discovered definitions and tag the ones
     * that declare a log channel.
     *
     * @param array<string, true> $before ids defined before discovery
     *
     * @return list<class-string<FacadeInterface>>
     */
    private static function collect(ContainerBuilder $container, array $before): array
    {
        $facades = [];

        foreach ($container->getDefinitions() as $id => $definition) {
            if (isset($before[$id]) || str_starts_with($id, '.') || $definition->isAbstract() || $definition->hasErrors()) {
                continue;
            }

            $class = $definition->getClass();

            if ($class === null || !class_exists($class)) {
                continue;
            }

            if (is_subclass_of($class, FacadeInterface::class)) {
                $container->removeDefinition($id);
                $facades[] = $class;

                continue;
            }

            if ((new ReflectionClass($class))->getAttributes(LogChannel::class) !== []) {
                $definition->addTag(self::LOG_CHANNEL_TAG);
            }
        }

        sort($facades);

        return $facades;
    }
}
