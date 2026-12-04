---
title: 'Container, service discovery and facades on Symfony DependencyInjection'
status: accepted
date: 2026-12-04
last-updated: 2026-12-04
lang: en
domains: [framework, kernel, container]
deciders: [leadership]
decision: 'Services are discovered by registerClasses() and private by default; core lookups go through Symfony locators; facades swap through an outermost decorator on each facade accessor, so the swap holds on the compiled and on the dumped container; controller bases read a subscribed locator; products compose through module extensions and compiler passes on the one container.'
related: [FW-001, FW-012, FW-015, FW-016, FW-019, FW-020, FW-024, FW-025]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/kernel-boot-lifecycle.md]
---

# FW-022: Container, service discovery and facades on Symfony DependencyInjection

## Context

Every product built on the framework (the standalone runtime, a Moodle plugin, a WordPress plugin) resolves its services from one container compiled by `symfony/dependency-injection`. Four parts of that container work differently from Symfony and need one design before any code changes:

- **Discovery.** A static scanner registers classes by name suffix, skips fixed directory names and makes every service public. Symfony registers a whole resource with `FileLoader::registerClasses()`, filters it with an `exclude` glob and `#[Exclude]`, and keeps services private.
- **Lookups by id.** The kernel, the command bus, the form and Inertia resolvers and the module base fetch services by id with `has()`/`get()`. With private services, the container removes whatever nothing injects, and those lookups silently see `has() === false`. One of them is the login guard: a missing authenticator would open a protected route.
- **Facades.** A facade keeps a swapped instance only in its own static cache. A swap does not reach the container, so code that resolves the same service by id, or as an action argument, still gets the original. The facade container is a single static slot, so two products with their own kernels in one PHP process (WordPress) overwrite each other. The framework's `HookFacade` is `final`, so a product cannot move it into its own slot.
- **Composition.** A product has no Symfony-shaped way to add container extensions or compiler passes from its modules.

The swap is the hard part. Laravel's `Facade::swap()` stores the instance in the facade cache and calls `$app->instance()`, so every later resolution of the accessor returns the swapped instance. A compiled Symfony container has no equivalent:

- the compiled `ContainerBuilder` refuses `set()` on a non-synthetic definition (`BadMethodCallException`);
- the dumped container refuses `set()` on a private or already initialized service, and on a public alias it only rebinds `get()` by that id, while every service wired to the definition keeps the original.

## Decision

### Discovery

- `Middag\Framework\Kernel\ServiceDiscovery` registers a product's classes with `FileLoader::registerClasses()` over a prototype definition (autowire and autoconfigure on). The suffix lists and the fixed ignored directories go away. The filter is the `exclude` glob plus Symfony's `#[Exclude]`, `#[When]` and `#[WhenNot]`. The default `exclude` covers `Entity`, `Dto` and `Domain/Model` directories.
- If the product has `config/services.php`, the kernel loads it with the `PhpFileLoader`, after discovery, so explicit definitions win.
- Singly implemented project interfaces get Symfony's private alias (`registerAliasesForSinglyImplementedInterfaces()`). `#[AsAlias]` works as in Symfony.
- The framework's own default bindings move to `Middag\Framework\Kernel\FrameworkDefaults::register(ContainerBuilder $container)`, called by the `ContainerFactory`.
- Domain classes may use the attributes of `symfony/dependency-injection` (`#[Autowire]`, `#[AsAlias]`, `#[Exclude]`, `#[When]`, `#[Lazy]`, `#[Target]` and the rest). The framework's own `#[Lazy]` is removed: Symfony's `#[Lazy]` is read by its `RegisterAutoconfigureAttributesPass`.
- `ServiceDiscovery` does not register facade classes as services. It records every concrete `FacadeInterface` implementation it meets and hands the list to the visibility pass below.

### Environment

`Middag\Framework\Shared\Util\Environment` uses Symfony's names: `dev`, `test` and `prod`. The mapping from a host's own value (a Moodle debug level, `WP_ENVIRONMENT_TYPE`, `APP_ENV`) to one of the three lives in the framework, in one normalization function, never in an adapter. `#[When('prod')]` resolves against these names.

### Private by default, and locators for every core lookup

- Discovered services and framework defaults are private.
- No core class reads a service by id from the full container. Each former lookup becomes constructor injection or a Symfony `ServiceLocator` built by a compiler pass from a tag:

  | Former lookup | Replacement |
  |---|---|
  | Message handlers by name | the Messenger handler locator built by `MessengerPass` (FW-008) |
  | Route middleware by class | a locator of services tagged `middag.route_middleware` |
  | Module hooks | a locator of services tagged `middag.hook_register` (autoconfigured on `HookRegisterInterface`) |
  | Controllers | the controller locator of the controller resolver (FW-001), tag `controller.service_arguments` |
  | Kernel services (authenticator, capability checker, exception renderer, logger, translator, session layer) | constructor arguments of the kernel and its listeners |
  | Form, form request and Inertia argument resolvers | constructor arguments of each value resolver (FW-019) |

- The authenticator reaches the access listener by injection, so using it keeps it alive. A route that requires login with no authenticator fails closed (FW-020, Security defaults #1).
- `Middag\Framework\Kernel\Container\HostVisibilityPass` is the only place that calls `setPublic(true)`. It makes public every definition or alias tagged:
  - `middag.facade_accessor`: the service id a facade resolves;
  - `middag.host_entry`: an id that host code outside the container reads by id (a Moodle `lib.php` callback, a scheduled task class, a WordPress hook callback).
- The pass also accepts a list of facade classes and tags the accessor of each one. The list comes from `ServiceDiscovery` in the standalone runtime and from the host's `FacadeLoaderInterface` implementation in an adapter. An accessor that names no service fails the compile.
- `FrameworkDefaults` tags the accessor of the framework's `HookFacade` (`HookManagerInterface`) itself.
- `Middag\Framework\Kernel\Container\KernelPasses::register(ContainerBuilder $container)` adds the framework's compiler passes (visibility, facade swap and the core locator passes) to any builder. The `ContainerFactory` calls it. A host that builds its own `ContainerBuilder` calls it too.
- Pass order, all in `PassConfig::TYPE_BEFORE_OPTIMIZATION`: the visibility pass runs before the facade swap pass (higher priority), and both run before Symfony's `DecoratorServicePass`, which copies the decorated service's public flag to the decorator alias.

### Compiled and dumped container

- The container is compiled once per boot and never changed afterwards (FW-012).
- With a cache directory, the `ContainerFactory` dumps the compiled container with `PhpDumper` into a `ConfigCache` keyed by environment and debug flag, and loads the dumped class on later boots. With debug on, the builder tracks resources so the cache refreshes when a source file changes. With debug off, the cache is trusted until it is cleared.
- Without a cache directory, the builder runs with `setResourceTracking(false)`, because resources are only useful to a cache.
- Synthetic services are set on the dumped container exactly as on the compiled builder (`set()` accepts synthetic ids in both).
- Everything in this record, the facade swap included, behaves the same on the compiled builder and on the dumped container.

### Facades

`Middag\Framework\Kernel\Facade\AbstractFacade` follows `Illuminate\Support\Facades\Facade`:

```php
abstract class AbstractFacade implements FacadeInterface
{
    protected static bool $cached = true;

    public static function setFacadeContainer(?ContainerInterface $container): void;
    public static function getFacadeRoot(): object;
    public static function swap(object $instance): void;
    public static function clearResolvedInstance(?string $name = null): void;
    public static function clearResolvedInstances(): void;
    public static function __callStatic(string $method, array $args): mixed;

    protected static function facadeSlot(): string; // the class whose slot this facade uses
}
```

`getFacadeAccessor()` stays `public static` (from `FacadeInterface`). `disableCache()`, `enableCache()` and `reset()` are removed. A facade opts out of the instance cache as in Laravel, by redeclaring `protected static bool $cached = false;`.

**Swap mechanism.** For every id tagged `middag.facade_accessor`, `Middag\Framework\Kernel\Facade\FacadeSwapPass` registers a decorator:

```php
$container->register($id.'.swappable', $class)
    ->setDecoratedService($id, null, \PHP_INT_MIN)   // outermost: applied after every other decorator
    ->setShared(false)
    ->setFactory([new Reference('middag.facade_swaps'), 'resolve'])
    ->setArguments([$id, new ServiceClosureArgument(new Reference('.inner'))]);
```

`middag.facade_swaps` is an `@internal` `FacadeSwapRegistry`: a map of overrides from accessor id to instance, made public by the visibility pass. `resolve($id, $inner)` returns the override when there is one and otherwise `$inner()`, the original shared service. Because the decorator is not shared, every resolution of the accessor runs the factory. Because it replaces the accessor id itself, every path that resolves the id goes through it, with no consulting code of its own:

- the facade root;
- access by id (an adapter's `Kernel::get()`, a host entry, a `ServiceLocator` entry, a base controller's `container()`);
- an action argument resolved by Symfony's `ServiceValueResolver`;
- constructor injection of a service that is built after the swap.

Without a swap, the accessor still resolves to the same shared instance on every call. The decorator only adds one factory call.

**Swap semantics.**

- `swap($instance)` stores the instance in the facade's cache and, when the slot has a container, registers it as the override of the accessor. Every later resolution returns it, as after Laravel's `$app->instance()`.
- An object built before the swap keeps the instance it received, as in Laravel. To change a dependency that is already injected, a test replaces the definition before the compile, as in Symfony.
- When the accessor names a class or an interface, `swap()` refuses an instance of another type with an `InvalidArgumentException`, instead of failing later with a `TypeError`.
- `swap()` on a facade whose accessor is not tagged `middag.facade_accessor` throws a `LogicException` that names the tag.
- `clearResolvedInstance(?string $name = null)` drops the cached instance and the override of that accessor (the facade's own accessor when `$name` is null). The next resolution returns the original service. `clearResolvedInstances()` does the same for every accessor in the slot.
- With no container in the slot, `swap()` only fills the facade cache, as Laravel does without `$app`.

**Magic calls.** `__callStatic()` forwards to a public method of the root. A method that is missing or not public goes to the root's `__call()` when it has one. Without `__call()`, it throws `BadMethodCallException`, never a visibility `Error`.

**Slot per facade base.** The container and the instance cache are kept per slot, keyed by `facadeSlot()`:

- the default slot is `AbstractFacade::class`, shared by every facade that does not override `facadeSlot()`;
- a product with its own kernel declares an abstract base whose `facadeSlot()` returns its own class, and calls `ProductFacade::setFacadeContainer($container)` at boot;
- `HookFacade` is no longer `final`. A product moves it into its slot with `final class ProductHookFacade extends HookFacade { protected static function facadeSlot(): string { return ProductFacade::class; } }`.

Moodle runs one kernel per process, so its facades use the default slot. WordPress runs one kernel per plugin, so each product declares its slot.

**Loader.** The framework ships `FacadeLoaderInterface` and no concrete loader. The interface gains `getDefinitions(): array<string, class-string<FacadeInterface>>` (short name to class). A host implements it, and the visibility pass receives its result before the compile.

### Controller bases

`Middag\Framework\Http\Controller\AbstractController` follows Symfony's `AbstractController`:

```php
abstract class AbstractController implements ServiceSubscriberInterface
{
    use ApiResponses;

    protected Psr\Container\ContainerInterface $container;

    #[Required]
    public function setContainer(Psr\Container\ContainerInterface $container): ?Psr\Container\ContainerInterface; // returns the previous one

    public static function getSubscribedServices(): array;

    final protected function container(): Psr\Container\ContainerInterface;   // LogicException without a container

    public function setRequest(Request $request): void;   // stores it, then calls initializeRequest()
    protected function initializeRequest(): void;          // per-request hook for host bases
    protected function generateUrl(string $route, array $parameters = [], int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): string;
    protected function redirectToRoute(string $route, array $parameters = [], int $status = 302): RedirectResponse;
    protected function createNotFoundException(string $message = 'Not Found', ?\Throwable $previous = null): NotFoundHttpException;
}
```

- `ServiceDiscovery` autoconfigures `ServiceSubscriberInterface` with the `container.service_subscriber` tag. Symfony's `RegisterServiceSubscribersPass` and `ResolveServiceSubscribersPass` then inject a locator that holds only the subscribed ids.
- `getSubscribedServices()` returns optional entries (`'?'.FQCN`), keyed by class name. Every service a base helper reads is subscribed, and a helper never reads an id that is not subscribed. A subclass extends the list with `array_merge(parent::getSubscribedServices(), [...])`. `getService()` is removed, as Symfony removed `AbstractController::get()`.
- `container()` returns the subscribed locator. When no container was set, it throws a `LogicException` that says the controller was built outside the resolver and was not registered as a service subscriber. It is `final`.
- `redirectToRoute()` and `generateUrl()` throw `RouteNotFoundException` for an unknown route, and a `LogicException` when no URL generator is subscribed. They never return an empty URL.
- The controller resolver (FW-001) runs the same check as FrameworkBundle's `ControllerResolver::instantiateController()`: a controller base built without a container is a `LogicException`.
- `ApiResponses` is a trait of the base: `errorResponse()`, `created()`, `noContent()`, `notFound()`, `forbidden()` and `unauthorized()`.
- Host rule: a host base (Moodle) inherits `container()` and does not redeclare it. A host base never declares a `private` `container()` (WordPress).

### Product composition

A product composes on the same `ContainerBuilder`, as bundles do in Symfony. There is no second container.

- `AbstractModule` gains two hooks with the names and the order of Symfony's bundle hooks:
  - `getContainerExtension(): ?ExtensionInterface`, null by default;
  - `build(ContainerBuilder $container): void`, empty by default, where a module adds compiler passes and autoconfiguration.
- Before the compile, the module loader takes modules in dependency order. For each one it registers the extension with `registerExtension()`, calls `loadFromExtension($alias, [])` when no configuration was given (so the extension loads with no config, as Symfony's kernel does), and then calls `build()`.
- After the compile, `register()` and `boot()` keep their current place in the boot sequence (FW-012).
- A module never adds a binding after the compile.

## Symfony/Laravel reference

| Behaviour | Reference (7.4: `symfony/*` v7.4.25; 8.1: `symfony/*` v8.1.13) |
|---|---|
| Compiled builder refuses `set()` on a non-synthetic definition | DI `ContainerBuilder.php` 7.4 `:538-548`; 8.1 `:536-546` |
| Dumped container: `set()` refuses private (7.4 `:159`, 8.1 `:160`) and initialized (7.4 `:162`, 8.1 `:163`) services; on an alias it only drops the alias (7.4 `:165`, 8.1 `:166`) | DI `Container.php` 7.4 `:140-176`; 8.1 `:141-177` |
| Decoration: `.inner` renaming and the decorator alias inherits the decorated public flag | DI `Compiler/DecoratorServicePass.php` 7.4 `:59`, `:115`, `:125`; 8.1 `:63`, `:119`, `:129` |
| `setDecoratedService()` priority, `setShared()`, `setFactory()` | DI `Definition.php` 7.4 `:136`, `:530`, `:101`; 8.1 `:143`, `:537`, `:108` |
| Closure argument to the inner service | DI `Argument/ServiceClosureArgument.php` 7.4 and 8.1 `:21` |
| Action arguments from the controller locator | HttpKernel `DependencyInjection/RegisterControllerArgumentLocatorsPass.php` 7.4 and 8.1 `:54`; `Controller/ArgumentResolver/ServiceValueResolver.php` 7.4 and 8.1 `:33` |
| Pass order: decorators before unused definitions are removed | DI `Compiler/PassConfig.php` 7.4 `:69`, `:87`; 8.1 `:70`, `:88` |
| Discovery of a resource | DI `Loader/FileLoader.php` `registerClasses()` 7.4 `:120`, 8.1 `:128`; `#[Exclude]` 7.4 `:164`, 8.1 `:165`; `#[When]`/`#[WhenNot]` 7.4 `:170-171`, 8.1 `:171-172`; private aliases for single implementations 7.4 `:260`, 8.1 `:275` |
| Resource tracking switch | DI `ContainerBuilder.php` `setResourceTracking()` 7.4 `:184`, 8.1 `:186` |
| Symfony's `#[Lazy]` read by autoconfiguration | DI `Attribute/Lazy.php` 7.4 and 8.1 `:15`; `Compiler/RegisterAutoconfigureAttributesPass.php` 7.4 and 8.1 `:48` |
| Locators | DI `Compiler/ServiceLocatorTagPass.php` `register()` 7.4 and 8.1 `:112` |
| Dump into a config cache | DI `Dumper/PhpDumper.php` `dump()` 7.4 `:131`, 8.1 `:133`; HttpKernel `Kernel.php` 7.4 `:420-426`, `:709`; 8.1 moved to DI `Kernel/KernelTrait.php` `:120`, `:359`, `:470` |
| Service subscribers | Contracts `ServiceSubscriberInterface.php` v3.8.1 `:31`, `:61`; DI `Compiler/RegisterServiceSubscribersPass.php` 7.4 and 8.1 `:38`, `:131-133`; `Compiler/ResolveServiceSubscribersPass.php` 7.4 and 8.1 `:32`, `:43-45` |
| Controller base container | FrameworkBundle `Controller/AbstractController.php` 7.4 `:59-72`, 8.1 `:61-74`; `Controller/ControllerResolver.php` 7.4 and 8.1 `:28-32` |
| Bundle hooks | 7.4 HttpKernel `Bundle/Bundle.php` `build()` `:54`, `getContainerExtension()` `:63`; 8.1 moved to DI `Kernel/BundleInterface.php` `:38`, `:43` and `Kernel/AbstractBundle.php` `:47`, `:63` |
| Kernel registers each bundle extension, then calls `build()` | 7.4 HttpKernel `Kernel.php` `:662-663`, `:672`, `:682`; 8.1 DI `Kernel/KernelTrait.php` `:318-319`, `:330`, `:341` |
| Extensions loaded without config | `ContainerBuilder::loadFromExtension()` 7.4 `:487`, 8.1 `:485`; 7.4 HttpKernel `DependencyInjection/MergeExtensionConfigurationPass.php` `:27-41`; 8.1 the same logic moved to DI `Compiler/MergeExtensionConfigurationPass.php` `:38-50`, and the HttpKernel class is deprecated (`:16`) |
| Laravel swap | `illuminate/support` v13.45.0 `Facades/Facade.php`: `$cached` `:40`, `swap()` `:182-189`, `resolveFacadeInstance()` `:232-246`, `clearResolvedInstance()` `:253-256`, `setFacadeApplication()` `:342`; `illuminate/container` v13.45.0 `Container.php` `instance()` `:604`, `rebound()` `:744` |

The swap mechanism was run against both lines, on the compiled builder and on the dumped container. Results:

- before a swap, access by id returns the original;
- after a swap, access by id, a service built after the swap and an action argument through `ServiceValueResolver` all return the swapped instance;
- a service built before the swap keeps the original;
- clearing returns the same shared original;
- a swap of an untagged id is refused;
- a user decorator on the accessor still applies, and the swap wins over it.

The same run shows `set()` failing on the compiled builder, and only rebinding `get()` by id on the dumped container.

## Deliberate exceptions

- **The swap is limited to facade accessors.** Laravel's `instance()` rebinds any binding. Here only ids tagged `middag.facade_accessor` are swappable. Decorating every service would make every service non-shared at the outer layer, and a swap of an arbitrary private id would bypass the compile-time wiring that FW-012 freezes.
- **`clearResolvedInstance()` also restores the container.** In Laravel it only clears the facade cache, and the swapped binding stays until the application is rebuilt for the next test. Here a container can outlive a test, so clearing restores the original.
- **`swap()` checks the type** of the instance against a class or interface accessor. Laravel accepts any value.
- **`getFacadeAccessor()` is `public static`** (from `FacadeInterface`), so the visibility pass and host loaders can read it without reflection. In Laravel it is protected.
- **No Mockery helpers** (`shouldReceive()`, `spy()`, `partialMock()`, `expects()`) and no `isFake()`: the framework does not depend on Mockery or on Laravel's `Fake` marker.
- **Magic calls never raise a visibility `Error`.** A missing or non-public method goes to the root's `__call()`, or throws `BadMethodCallException`.
- **`container()` is the framework's name.** Symfony's base exposes only the `$container` property. The framework keeps the property and adds a `final` accessor that fails with a clear message.
- **Module hooks keep the framework's names** (`AbstractModule`, not `Bundle`). `BundleInterface` moved from HttpKernel to DependencyInjection between 7.4 and 8.1, and Symfony's interface also carries `boot()`, `shutdown()`, `getPath()` and `setContainer()` with kernel semantics the framework does not have. The two hooks a module needs (`getContainerExtension()`, `build()`) keep Symfony's names, signatures and order.
- **Extensions load through `loadFromExtension($alias, [])`** and not through a merge pass subclass, because that pass changed packages between 7.4 and 8.1.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| Discovery by `registerClasses()`, `exclude` glob, `#[Exclude]`, `#[When('prod')]` | `tests/Kernel/ServiceDiscoveryTest` | planned |
| `dev`/`test`/`prod`, host mapping in the framework | `tests/Kernel/EnvironmentNamesTest` | planned |
| Symfony's `#[Lazy]` honoured, the framework attribute gone | `tests/Kernel/ServiceDiscoveryTest` (`lazy`) | planned |
| Swap, by facade and by id; built-before keeps the original; clear restores | `tests/Kernel/Facade/AbstractFacadeSemanticsTest` | planned |
| Swap reaches an action argument through `ServiceValueResolver` | `tests/Http/Controller/FacadeSwapArgumentTest` | planned |
| Swap holds on the dumped container | `tests/Kernel/CachedContainerParityTest` (`swap`) | planned |
| Swap refuses an untagged accessor and a wrong type | `tests/Kernel/Facade/AbstractFacadeSemanticsTest` (`refusals`) | planned |
| `__callStatic()` to `__call()`, otherwise `BadMethodCallException` | `tests/Kernel/Facade/AbstractFacadeSemanticsTest` (`magic`) | planned |
| Slot per facade base; `ProductHookFacade` in a product slot; two kernels do not collide | `tests/Kernel/Facade/FacadeSlotTest` | planned |
| Private by default; handler, route middleware, module hook, authenticator and facades still work | `tests/Kernel/PrivateByDefaultTest` | planned |
| Only the visibility pass makes services public | `tests/Kernel/Container/HostVisibilityPassTest` | planned |
| A host-built `ContainerBuilder` gets the same passes | `tests/Kernel/Container/KernelPassesTest` | planned |
| Dumped container resolves the same public ids as the in-memory one | `tests/Kernel/CachedContainerParityTest` | planned |
| Controller base: subscribed ids only, `LogicException` without a container, `redirectToRoute()` throws on an unknown route | `tests/Http/Controller/ControllerServiceSubscriberTest` | planned |
| Module extension loaded without config; module compiler pass runs | `tests/Kernel/Module/ModuleCompositionTest` | planned |

## Consumer impact

- **middag-io/moodle:**
  - its own `Runtime\Facade\AbstractFacade` and the override map in `Kernel::get()`/`Kernel::swap()` go away; Moodle facades extend the framework's `AbstractFacade` in the default slot;
  - the `setBuilder` path calls `KernelPasses::register()`;
  - its `FacadeLoader` implements `getDefinitions()` and feeds the visibility pass;
  - ids that Moodle callbacks read by id are tagged `middag.host_entry`;
  - its controller base inherits `container()` and drops its own.
- **middag-io/wordpress:**
  - each product declares its facade base with its own `facadeSlot()` and, if it uses hooks through a facade, a `ProductHookFacade`;
  - the private `container()` of `AbstractWpController` goes away;
  - the adapter implements `FacadeLoaderInterface` or passes the product's facade classes to the visibility pass;
  - hook callbacks that resolve by id are tagged `middag.host_entry`.
- **Demo:**
  - `domain/` uses Symfony DI attributes and no facade slot of its own;
  - each target composes its modules through `getContainerExtension()` and `build()`;
  - tests swap through facades or replace definitions before the compile.
- **Boilerplates:**
  - the Moodle boilerplate inherits the Moodle facade and slot rules;
  - the WordPress boilerplate ships the product facade base and the `ProductHookFacade` pattern;
  - both use `exclude` for `Entity`, `Dto` and `Domain/Model`, and never rely on a public service they did not tag.
