<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Routing;

use InvalidArgumentException;
use LogicException;
use Middag\Framework\Http\Contract\RouteLoaderInterface;
use Psr\Container\ContainerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionAttribute;
use ReflectionClass;
use SplFileInfo;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Registers the #[Route] attributes of controller classes in a Symfony
 * RouteCollection.
 *
 * Attribute reading is Symfony's own AttributeClassLoader, so every argument
 * of #[Route] behaves as in Symfony: methods, requirements, defaults, host,
 * schemes, condition, options, utf8, priority, alias, localized paths and env,
 * plus the class-level #[Route] (path and name prefix, methods, requirements,
 * defaults, host, schemes, condition). A route without a name gets Symfony's
 * generated name (the lowercased class and method, with `_1`, `_2` for the
 * further unnamed routes on the same method), a method parameter with a
 * default value makes its placeholder optional, and the class prefix and the
 * method path are concatenated as Symfony does (`/api` plus an empty path is
 * `/api`). The routes are added to the given collection, with their priority
 * and aliases.
 *
 * The `_controller` default stays the array `[class, method]`; an invokable
 * class with #[Route] only on the class gets `[class, '__invoke']`.
 *
 * Routes and classes that declare `env` are loaded as in Symfony: only when
 * the loader's own env is one of the declared values. The env is Symfony's
 * short name (`dev`, `test`, `prod`); with a null env (the default) every
 * route or class that declares `env` is skipped. Routes without `env` load in
 * every environment.
 *
 * A `condition` is evaluated when the HTTP kernel matches the request, with
 * the variables `context`, `request` and `params`; the full-stack `env()` and
 * `service()` functions are not available. It needs
 * symfony/expression-language: without it, loading a route with a condition
 * throws a LogicException.
 *
 * Platform-specific route loaders decorate this with adapter-specific base
 * URL resolution and controller registration.
 *
 * @api
 */
final readonly class RouteLoader implements RouteLoaderInterface
{
    /**
     * @param null|string $env the route environment (`dev`, `test` or `prod`) matched against
     *                         `#[Route(env: ...)]`; null loads no route that declares `env`.
     *                         The host passes its own environment, resolved by its own
     *                         `Environment` and mapped with {@see RouteEnvironment::fromFrameworkEnvironment()}.
     */
    public function __construct(
        private ?string $env = null,
    ) {}

    /**
     * Load the #[Route] attributes of a controller class into the collection.
     *
     * A null class name loads nothing. The controller is registered in a
     * ContainerBuilder (autowired, autoconfigured, public) unless the container
     * already holds it.
     *
     * @throws InvalidArgumentException when the class does not exist or is abstract
     * @throws LogicException           when a route has a condition and symfony/expression-language is not installed
     */
    public function loadRoutes(
        RouteCollection $routes,
        ContainerInterface $container,
        ?string $className = null,
    ): void {
        if ($className === null) {
            return;
        }

        if (!class_exists($className)) {
            throw new InvalidArgumentException(sprintf('Class "%s" does not exist.', $className));
        }

        $this->loadClass($routes, $container, new ReflectionClass($className));
    }

    /**
     * Opt-in route auto-discovery: enumerate every controller under the given
     * directories, collect its #[Route] attributes, and register them in the
     * collection — no manual class-by-class {@see loadRoutes()} list.
     *
     * This is the discovery → RouteCollection bridge (issue #61). The manual
     * {@see loadRoutes()} path is untouched and remains the default; a host
     * calls this only when it wants convention-based registration. Each module
     * or extension contributes its own controller directory, so pass the union
     * of those directories here.
     *
     * Registration order is deterministic: candidate controllers are sorted by
     * fully-qualified class name before loading, so the resulting collection is
     * identical regardless of directory argument order or filesystem read order.
     * A class discovered through two directories is loaded once (deduplicated by
     * FQCN). Only concrete classes that actually carry a #[Route] (class-level or
     * on a method) are registered: abstract classes are skipped, and a plain
     * class without routes never enters the container.
     *
     * Compiled-route caching is intentionally out of scope: the matcher is
     * rebuilt per request today (see HttpKernel), so discovery runs per request
     * as well. No host (Moodle/WordPress) dependency is used.
     *
     * @param list<string> $directories absolute directory paths to scan recursively
     */
    public function discoverRoutes(
        RouteCollection $routes,
        ContainerInterface $container,
        array $directories,
    ): void {
        $controllers = [];

        foreach ($directories as $directory) {
            if (!is_dir($directory)) {
                continue;
            }

            foreach ($this->routableControllersIn($directory) as $className) {
                $controllers[$className] = true;
            }
        }

        $ordered = array_keys($controllers);
        sort($ordered);

        foreach ($ordered as $className) {
            $this->loadClass($routes, $container, new ReflectionClass($className));
        }
    }

    /**
     * Find every concrete, route-carrying controller class declared under a
     * directory tree.
     *
     * @return list<class-string>
     */
    private function routableControllersIn(string $directory): array
    {
        $found = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $className = $this->fqcnFromFile($file->getPathname());
            if ($className === null) {
                continue;
            }
            if (!class_exists($className)) {
                continue;
            }

            $reflection = new ReflectionClass($className);
            if ($reflection->isAbstract()) {
                continue;
            }
            if (!$this->hasAnyRoute($reflection)) {
                continue;
            }

            $found[] = $className;
        }

        return $found;
    }

    /**
     * Does the class declare a #[Route] at class level or on any method, as
     * Symfony's attribute loader reads them?
     *
     * @param ReflectionClass<object> $reflection
     */
    private function hasAnyRoute(ReflectionClass $reflection): bool
    {
        if ($reflection->getAttributes(Route::class, ReflectionAttribute::IS_INSTANCEOF) !== []) {
            return true;
        }

        foreach ($reflection->getMethods() as $method) {
            if ($method->getAttributes(Route::class, ReflectionAttribute::IS_INSTANCEOF) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extract the single fully-qualified class name declared in a PHP file by
     * tokenizing its `namespace` + `class` declarations.
     *
     * The tokenizer is deliberate: discovered controllers live in module and
     * extension trees with their own PSR-4 roots, so a path→namespace convention
     * (as in ServiceProvider) does not generalize. Interfaces, traits and enums
     * are ignored — only a `class` declaration yields an FQCN. Anonymous
     * classes (`new class`) and the `::class` constant are skipped.
     *
     * @return null|class-string
     */
    private function fqcnFromFile(string $path): ?string
    {
        $source = file_get_contents($path);
        if ($source === false) {
            return null;
        }

        $tokens = token_get_all($source);
        $namespace = '';
        $count = count($tokens);

        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (!is_array($token)) {
                continue;
            }

            if ($token[0] === T_NAMESPACE) {
                $namespace = $this->readName($tokens, $i);

                continue;
            }

            if ($token[0] === T_CLASS) {
                $prev = $this->previousSignificant($tokens, $i);
                if (is_array($prev) && $prev[0] === T_DOUBLE_COLON) {
                    continue;
                }

                $name = $this->readName($tokens, $i);
                if ($name === '') {
                    continue;
                }

                return $namespace === '' ? $name : $namespace . '\\' . $name;
            }
        }

        return null;
    }

    /**
     * Read the namespaced name that follows a `namespace` or `class` keyword at
     * index $i, advancing $i past the consumed name tokens.
     *
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function readName(array $tokens, int &$i): string
    {
        $name = '';
        $count = count($tokens);
        $j = $i + 1;

        for (; $j < $count; ++$j) {
            $token = $tokens[$j];

            if (is_array($token)) {
                if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    if ($name !== '') {
                        break;
                    }

                    continue;
                }

                if (in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR], true)) {
                    $name .= $token[1];

                    continue;
                }
            }

            break;
        }

        $i = $j;

        return trim($name, '\\');
    }

    /**
     * The nearest non-whitespace, non-comment token before index $i.
     *
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     *
     * @return null|array{0: int, 1: string, 2: int}|string
     */
    private function previousSignificant(array $tokens, int $i): array|string|null
    {
        for ($j = $i - 1; $j >= 0; --$j) {
            $token = $tokens[$j];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $token;
        }

        return null;
    }

    /**
     * Register the controller and add the routes Symfony's attribute loader
     * reads from it.
     *
     * @param ReflectionClass<object> $reflection
     *
     * @throws InvalidArgumentException when the class is abstract
     */
    private function loadClass(
        RouteCollection $routes,
        ContainerInterface $container,
        ReflectionClass $reflection,
    ): void {
        $className = $reflection->getName();

        if ($reflection->isAbstract()) {
            throw new InvalidArgumentException(sprintf('Attributes from class "%s" cannot be read as it is abstract.', $className));
        }

        // Register the controller as discovered services are registered,
        // unless the host already defined it.
        if ($container instanceof ContainerBuilder && !$container->has($className)) {
            $definition = $container->register($className);
            $definition->setAutowired(true);
            $definition->setAutoconfigured(true);
            $definition->setPublic(true);
        }

        $routes->addCollection((new AttributeRouteControllerLoader($this->env))->load($className));
    }
}
