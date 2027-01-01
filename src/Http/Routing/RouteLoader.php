<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Routing;

use InvalidArgumentException;
use LogicException;
use Middag\Framework\Http\Contract\RouteLoaderInterface;
use Middag\Framework\Http\Contract\RouteMiddlewareInterface;
use Psr\Container\ContainerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionAttribute;
use ReflectionClass;
use SplFileInfo;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpKernel\Attribute\Cache;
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
 * A `condition` protects nothing. It chooses the route, so it runs before the
 * access check, for every caller. It must not read data of a person nor change
 * anything. Who has to protect a route uses `#[Auth]`.
 *
 * A routed controller that is not a service of the container fails at load
 * with a `LogicException` naming the class (FW-019); a static action fails
 * too. Controllers are registered by discovery or configuration, never here.
 *
 * Platform-specific route loaders decorate this with adapter-specific base
 * URL resolution.
 *
 * @api
 */
final readonly class RouteLoader implements RouteLoaderInterface
{
    /**
     * Controller attributes of Symfony 7.4/8.x that no listener of this kernel
     * handles, by short name under {@see self::SYMFONY_ATTRIBUTE_NAMESPACE}.
     * Some of them do not exist on every supported Symfony line, so they are
     * compared by name and never loaded.
     */
    private const array UNSUPPORTED_ATTRIBUTES = ['RateLimit', 'Serialize', 'IsSignatureValid', 'Lock'];

    private const string SYMFONY_ATTRIBUTE_NAMESPACE = 'Symfony\Component\HttpKernel\Attribute\\';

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
     * A null class name loads nothing. The controller must already be a service
     * of the given container (in practice `middag.controller_locator`): the loader
     * registers nothing and never calls `setPublic(true)`.
     *
     * @throws InvalidArgumentException when the class does not exist or is abstract
     * @throws LogicException           when the class is not a service of the container (the message names the class),
     *                                  or a routed action is static,
     * @throws LogicException           when a route has a condition or a `#[Cache]` expression and symfony/expression-language is not installed,
     *                                  or declares a middleware that cannot run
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
     * on a method) are loaded: abstract classes and plain classes without routes
     * are skipped. A discovered controller must be a service of the container.
     *
     * Compiled-route caching is intentionally out of scope: the matcher is
     * rebuilt per request today, so discovery runs per request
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
     * (as in a suffix rule) does not generalize. Interfaces, traits and enums
     * are ignored — only a `class` declaration yields an FQCN. Anonymous
     * classes (`new class`) and the `::class` constant are skipped.
     *
     * The name is read from the source, not from the autoloader: the caller
     * checks that a class answers it before reflecting on it.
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

        // The loader adds no definition: a compiled container cannot take one, and a
        // controller outside the container would be built by `new` without injection.
        // Every routed controller is a service tagged `controller.service_arguments`, so
        // it is in `middag.controller_locator` (or in the container the host passes).
        if (!$container->has($className)) {
            throw new LogicException(sprintf('Routed controller "%s" is not registered as a service. Register it as a service tagged "controller.service_arguments": implement ControllerInterface, add #[AsController] or #[Route] (discovery registers it), or define it in the service configuration. The route loader never registers a controller.', $className));
        }

        $loaded = (new AttributeRouteControllerLoader($this->env))->load($className);

        $this->checkLoadedRoutes($loaded, $container);

        $routes->addCollection($loaded);
    }

    /**
     * Fails at load, naming the route, for what would otherwise fail on the
     * first request: a `#[Cache]` expression with no expression language
     * installed, and a route middleware that cannot run.
     *
     * @throws LogicException
     */
    private function checkLoadedRoutes(RouteCollection $loaded, ContainerInterface $container): void
    {
        $reader = new ActionAttributeReader();

        foreach ($loaded->all() as $name => $route) {
            $action = $this->actionOf($route->getDefault('_controller'));

            if (null === $action) {
                continue;
            }

            $this->checkNotStatic($name, $action[0], $action[1]);
            $this->checkCacheExpressions($name, $action[0], $action[1]);
            $this->checkUnsupportedAttributes($name, $action[0], $action[1]);

            $ids = $reader->middlewareIds($action[0], $action[1]);
            $declared = $route->getDefault(RouteMiddlewareStack::MIDDLEWARE_DEFAULT);

            foreach (is_array($declared) ? $declared : [] as $id) {
                if (is_string($id) && !in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }

            foreach ($ids as $id) {
                $this->checkMiddleware($name, $id, $container);
            }
        }
    }

    /**
     * @return null|array{0: class-string, 1: string}
     */
    private function actionOf(mixed $controller): ?array
    {
        if (is_string($controller) && str_contains($controller, '::')) {
            $controller = explode('::', $controller, 2);
        }

        if (is_array($controller) && 2 === count($controller) && is_string($controller[0]) && is_string($controller[1]) && class_exists($controller[0])) {
            return [$controller[0], $controller[1]];
        }

        return null;
    }

    /**
     * Symfony's controller resolver returns `'Class::method'` for a static
     * action when it cannot instantiate the class, so the resolver cannot refuse
     * it: the loader does, naming the route.
     *
     * @param class-string $class
     *
     * @throws LogicException
     */
    private function checkNotStatic(string $route, string $class, string $method): void
    {
        $reflection = new ReflectionClass($class);

        if ($reflection->hasMethod($method) && $reflection->getMethod($method)->isStatic()) {
            throw new LogicException(sprintf('Route "%s": the action %s::%s() is static, and a static action would run without injection or the access gate; make it an instance method.', $route, $class, $method));
        }
    }

    /**
     * Symfony controller attributes that need a listener this kernel does not
     * register do nothing, silently: a rate limit that never limits, a
     * signature that is never checked, a lock that is never taken. Refused at
     * load instead. Names are compared as strings because the classes exist
     * from Symfony 7.4, 8.1 or 8.2 only, and the attribute is never instantiated.
     *
     * @param class-string $class
     *
     * @throws LogicException
     */
    private function checkUnsupportedAttributes(string $route, string $class, string $method): void
    {
        $reflection = new ReflectionClass($class);
        $attributes = $reflection->getAttributes();

        if ($reflection->hasMethod($method)) {
            array_push($attributes, ...$reflection->getMethod($method)->getAttributes());
        }

        foreach ($attributes as $attribute) {
            $name = ltrim($attribute->getName(), '\\');
            $short = substr($name, strlen(self::SYMFONY_ATTRIBUTE_NAMESPACE));

            if (str_starts_with($name, self::SYMFONY_ATTRIBUTE_NAMESPACE) && in_array($short, self::UNSUPPORTED_ATTRIBUTES, true)) {
                throw new LogicException(sprintf(
                    'Route "%s": #[%s] on %s::%s() is not supported by this kernel, which registers no listener for it, so it would do nothing. Remove it, or use a route middleware (#[Middleware]) for the same rule.',
                    $route,
                    $name,
                    $class,
                    $method,
                ));
            }
        }
    }

    /**
     * A string `etag`, `lastModified` or `if` of a `#[Cache]` is an expression:
     * Symfony fails on the first request that evaluates it when
     * `symfony/expression-language` is missing; this fails when the routes
     * load. A closure or a date needs no package and passes.
     *
     * @param class-string $class
     */
    private function checkCacheExpressions(string $route, string $class, string $method): void
    {
        if (class_exists(ExpressionLanguage::class)) {
            return;
        }

        $reflection = new ReflectionClass($class);
        $attributes = [...$reflection->getAttributes(Cache::class, ReflectionAttribute::IS_INSTANCEOF)];

        if ($reflection->hasMethod($method)) {
            array_push($attributes, ...$reflection->getMethod($method)->getAttributes(Cache::class, ReflectionAttribute::IS_INSTANCEOF));
        }

        foreach ($attributes as $attribute) {
            // `if` exists on Symfony 8.x only, so the options are read as properties.
            $options = get_object_vars($attribute->newInstance());

            foreach (['etag', 'lastModified', 'if'] as $option) {
                if (is_string($options[$option] ?? null)) {
                    throw new LogicException(sprintf(
                        'Route "%s": the "%s" option of #[Cache] on %s::%s() is an expression, which needs symfony/expression-language. Run "composer require symfony/expression-language", or pass a closure.',
                        $route,
                        $option,
                        $class,
                        $method,
                    ));
                }
            }
        }
    }

    /**
     * A route middleware must be a class that implements the contract and, in a
     * builder, a service the locator can find.
     *
     * @throws LogicException
     */
    private function checkMiddleware(string $route, string $id, ContainerInterface $container): void
    {
        if (!class_exists($id) && (!$container instanceof ContainerBuilder || !$container->has($id))) {
            throw new LogicException(sprintf('Route "%s" declares middleware "%s", which does not exist.', $route, $id));
        }

        $class = $container instanceof ContainerBuilder && $container->has($id) ? $container->findDefinition($id)->getClass() ?? $id : $id;

        if (!is_a($class, RouteMiddlewareInterface::class, true)) {
            throw new LogicException(sprintf('Route "%s" declares middleware "%s", which must implement %s.', $route, $id, RouteMiddlewareInterface::class));
        }

        if ($container instanceof ContainerBuilder && !$container->has($id) && !$this->hasDefinitionOfClass($container, $id)) {
            throw new LogicException(sprintf('Route "%s" declares middleware "%s", which is not a service: register it as a service tagged "middag.route_middleware" (a class that implements %s is tagged automatically).', $route, $id, RouteMiddlewareInterface::class));
        }
    }

    private function hasDefinitionOfClass(ContainerBuilder $container, string $class): bool
    {
        foreach ($container->getDefinitions() as $definition) {
            if ($definition->getClass() === $class) {
                return true;
            }
        }

        return false;
    }
}
