---
title: 'Container, service discovery and facades on Symfony DependencyInjection'
status: accepted
date: 2026-12-04
last-updated: 2026-12-28
lang: en
domains: [framework, kernel, container]
deciders: [leadership]
decision: 'Services are discovered by registerClasses() and private by default; core lookups go through Symfony locators; facades swap through an outermost decorator on each facade accessor, so the swap holds on the compiled and on the dumped container; controller bases read a subscribed locator; components compose through module extensions and compiler passes on the one container.'
related: [FW-001, FW-007, FW-008, FW-010, FW-012, FW-013, FW-014, FW-015, FW-016, FW-019, FW-020, FW-021, FW-023, FW-024, FW-025]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/kernel-boot-lifecycle.md]
---

# FW-022: Container, service discovery and facades on Symfony DependencyInjection

## Context

Every component built on the framework (the standalone runtime, a Moodle plugin, a WordPress plugin) resolves its services from one container compiled by `symfony/dependency-injection`. Four parts of that container need one design before any code depends on them:

- **Discovery.** Symfony registers a whole resource with `FileLoader::registerClasses()`, filters it with an `exclude` glob and `#[Exclude]`, and keeps services private.
- **Lookups by id.** With private services, the container removes whatever nothing injects. Any lookup by id then silently sees `has() === false`. For the login guard that would open a protected route, so every core lookup needs a Symfony-shaped replacement.
- **Facades.** A facade swap has to reach the container, not only the facade's own cache, so code that resolves the same service by id, or as an action argument, sees the same instance. Two plugins with their own kernels in one PHP process (Moodle and WordPress) must not share a facade container.
- **Composition.** A component needs a Symfony-shaped way to add container extensions and compiler passes from its modules.

The swap is the hard part. Laravel's `Facade::swap()` stores the instance in the facade cache and calls `$app->instance()`, so every later resolution of the accessor returns the swapped instance. A compiled Symfony container has no equivalent:

- the compiled `ContainerBuilder` refuses `set()` on a non-synthetic definition (`BadMethodCallException`);
- the dumped container refuses `set()` on a private or already initialized service, and on a public alias it only rebinds `get()` by that id, while every service wired to the definition keeps the original.

## Decision

### Discovery

- `Middag\Framework\Kernel\ServiceDiscovery` registers a component's classes with `FileLoader::registerClasses()` over a prototype definition (autowire and autoconfigure on). The filter is the `exclude` glob plus Symfony's `#[Exclude]`, `#[When]` and `#[WhenNot]`. The default `exclude` covers `Entity`, `Dto` and `Domain/Model` directories.
- `ServiceDiscovery::register()`, `ServiceDiscovery::namespaceFromComposer()` and `ContainerFactory::build()` take `string $sourceDirectory = 'src'`, the directory under the project root that discovery reads; `build()` passes it to the other two. A host whose plugins keep their classes in `classes/` (Moodle) passes `'classes'` and gets no `LogicException` for a missing `src/`; a missing source directory still fails loudly. The value is a relative directory name: an absolute path or one with a `.` or `..` segment throws `InvalidArgumentException`. The `exclude` globs are relative to that directory. When `composer.json` has no PSR-4 entry for it, as with a Moodle plugin that the host autoloads, `$namespace` is required, and the `LogicException` names the directory given.
- If the component has `config/services.php`, the kernel loads it with the `PhpFileLoader` after discovery, so its explicit definitions win over discovered ones.
- Singly implemented project interfaces get Symfony's private alias (`registerAliasesForSinglyImplementedInterfaces()`). `#[AsAlias]` works as in Symfony.
- The framework's own default bindings are registered by `Middag\Framework\Kernel\FrameworkDefaults::register(ContainerBuilder $container, array $facadeClasses = [], bool $defaultSlot = true): array`, called by the `ContainerFactory` with the facade classes found so far and whether the composition is on the default slot. It binds `HookManager` to `HookManagerInterface` when the id is not bound (FW-007). It returns the facade classes it adds: `HookFacade` when the list holds no subclass of it, except when `$defaultSlot` is false and the hook manager is the one it bound.
- Domain classes may use the attributes of `symfony/dependency-injection` (`#[Autowire]`, `#[AsAlias]`, `#[Exclude]`, `#[When]`, `#[Lazy]`, `#[Target]` and the rest). Lazy services use Symfony's `#[Lazy]`, read by its `RegisterAutoconfigureAttributesPass`.
- `ServiceDiscovery` does not register facade classes as services. It records every concrete `FacadeInterface` implementation it meets and hands the list to the visibility and swap passes below.

### Environment

`Middag\Framework\Shared\Util\Environment` uses Symfony's names: `dev`, `test` and `prod`. One function, `Middag\Framework\Kernel\Loader\DiscoveryConditions::normalize(string $value): ?string`, maps any host or environment value to one of the three, or to null when it does not know the value. `Environment` treats null as `prod`. Discovery treats it as "no match", so a misspelled `#[When]` never registers a service by accident. Adapters only report the raw host value. They never map it.

The adapter reports its hint with the `@api` static `Environment::reportHostHint(?string $hint): void`, once, in its boot before the kernel is built. The value is kept in a process-wide boot slot (`Environment::$hostHint`, FW-016) that `Environment::reset()` clears, and `Environment::getEnvironment()` reads it after `PHPUNIT_TEST`, `MIDDAG_ENV` and `APP_ENV`. `ServiceDiscovery`, `#[When]` and the container cache key all call `Environment::getEnvironment()`, so they read one value. The subclass hook `detectHostEnvironment()` is removed: it does not reach calls made on the framework's own class.

| Source (first match wins) | Value | Environment |
|---|---|---|
| `PHPUNIT_TEST` constant defined and true | any | `test` |
| `MIDDAG_ENV`, then `APP_ENV` | `dev`, `development`, `local`, `debug` | `dev` |
| | `test`, `testing`, `ci` | `test` |
| | `prod`, `production`, `staging` | `prod` |
| Moodle hint reported by the adapter | Behat or PHPUnit site running | `test` |
| | `$CFG->debugdeveloper` true | `dev` |
| | otherwise | `prod` |
| WordPress hint reported by the adapter (`wp_get_environment_type()`) | `local`, `development` | `dev` |
| | `staging`, `production` | `prod` |
| None of the above | | `prod` |

`#[When('prod')]` resolves against these names.

Amendment of 2026-12-28. The table says how the application is built. `staging` is built as `prod`, so no development tool enters, and it is not the production: `Environment::isProduction()` answers false for it, and the new `Environment::isStaging()` answers true, whether a variable or the host says the name. Before, a WordPress site marked as staging counted as production. The adapter still reports the raw value and maps nothing.

Amendment of 2026-12-28. A class that `#[When]` or `#[WhenNot]` keeps out of production stays out, as before, and no longer in silence: the build that compiles the container writes one warning that names every such class. A start from the dump writes nothing, and production is never refused for it. Only the environment decides; the debug flag of the build lets nothing in. `ServiceDiscovery::leftOut(ContainerBuilder $container): array` gives the list to a host that builds its own `ContainerBuilder`.

### Private by default, and locators for every core lookup

- Discovered services and framework defaults are private.
- No core class reads a service by id from the full container. Each core lookup is constructor injection or a Symfony `ServiceLocator` built by a compiler pass from a tag:

  | Lookup | Tag | Pass | Locator or argument | Reader |
  |---|---|---|---|---|
  | Message handlers | `messenger.message_handler` | Symfony's `MessengerPass` | handlers locator | the bus (FW-008) |
  | Route middleware | `middag.route_middleware` | `Middag\Framework\Kernel\Container\RouteMiddlewareLocatorPass` | `middag.route_middleware_locator` | route middleware listener (FW-001) |
  | Module hooks | `middag.hook_register` (autoconfigured on `HookRegisterInterface`) | `Middag\Framework\Kernel\Container\TaggedLocatorPass` | `middag.hook_register_locator` | module boot (FW-025): a module reads only the classes it lists in `AbstractModule::HOOKS` and calls `register(HookManagerInterface $hooks)` on each, once |
  | Controllers | `controller.service_arguments` | `Middag\Framework\Kernel\Container\ControllerLocatorPass`; Symfony's `RegisterControllerArgumentLocatorsPass` | `middag.controller_locator`; `argument_resolver.controller_locator` | `LocatorControllerResolver` (FW-001); `ServiceValueResolver` (FW-019) |
  | Form, form request and Inertia entries | `middag.form`, `middag.form_request`, `middag.inertia_entry` | `TaggedLocatorPass`, one instance per tag | one locator per tag | their value resolvers (FW-019) |
  | Kernel services (authenticator, capability checker, exception renderer, logger, translator, session layer) | none | none | constructor arguments | the kernel listeners (FW-001, FW-010, FW-020, FW-021) |

  `KernelPasses::register()` adds every framework pass of this table. It also adds Symfony's `AddScheduleMessengerPass` and `MessengerPass`, as FW-008 describes.

- The authenticator reaches the access listener by injection, so using it keeps it alive. A route that requires login with no authenticator fails closed (FW-020).
- `Middag\Framework\Kernel\Container\HostVisibilityPass` is the only framework code that calls `setPublic(true)`, besides the synthetic definitions of `ContainerFactory` (the `Psr\Container\ContainerInterface` placeholder and the ids a host passes to `build()`), which Symfony requires public ("A synthetic service must be public"). Controllers become public through Symfony's own `RegisterControllerArgumentLocatorsPass`. The pass publishes:
  - every facade accessor id, whether that id is a definition or an alias;
  - every definition tagged `middag.host_entry`: an id that host code outside the container reads by id (a Moodle `lib.php` callback, a scheduled task class, a WordPress hook callback). Symfony aliases carry no tags, so a host entry is tagged on its definition, or listed by id in the pass's constructor.
- Facade accessor ids come from a list of facade classes, read through each class's `getFacadeAccessor()`: from `ServiceDiscovery` in the standalone runtime, from the host's `FacadeLoaderInterface::getDefinitions()` in an adapter, and from `FrameworkDefaults` for the framework's `HookFacade` (`HookManagerInterface`). A definition may also declare itself an accessor with the `middag.facade_accessor` tag. An accessor id that names no service fails the compile.
- `Middag\Framework\Kernel\Container\KernelPasses::register(ContainerBuilder $container, iterable $facadeClasses = [])` adds the framework's compiler passes (visibility, facade swap and the core locator passes) to any builder, and calls `EventDispatcherRegistrar::register()` (FW-007), which is idempotent. The `ContainerFactory` calls it. A host that builds its own `ContainerBuilder` calls it too.
- Pass order, all in `PassConfig::TYPE_BEFORE_OPTIMIZATION`, by priority:
  1. `FacadeSwapPass` at -8: below Symfony's own passes at 100 (`ResolveClassPass` has given every definition its class before a definition moves), below the module and component passes, which tag services at 11 to 99 ("Component composition"), and below the framework's tag consumers at 10 and 0, so every one of them sees the original definitions, and an accessor a module tags or redefines is decorated;
  2. `HostVisibilityPass` at -16: after the swap pass, so it publishes the accessor aliases and the registry the swap pass creates, and after the module passes, so a host entry they tag is published;
  3. Symfony's `ResettableServicePass` at -32, the priority FrameworkBundle uses on 7.4 and ServicesBundle on 8.1, where the Worker uses it (FW-008).

  All three run before Symfony's `DecoratorServicePass`, which applies every decorator in the optimization passes.
- `Middag\Framework\Kernel\Container\TestServiceContainerPass` is the one other framework pass that makes an id public, and only in the `test` environment ("Test-services locator").
- Below priority -8, an accessor id may be an alias to `.middag.facade.inner.<id>`. A compiler pass registered below -8 that reads an accessor's definition uses `ContainerBuilder::findDefinition()`, which follows aliases, and never `getDefinition()`, which throws on an alias.

### Test-services locator

Symfony's FrameworkBundle gives a test a `test.service_container` that reads private services. The framework does the same, with the framework's own authority and no exception to the module pass window:

- In the `test` environment only, `KernelPasses::register()` calls `TestServiceContainerPass::register($container, $environment)`. The environment is the container's `kernel.environment` when the composition set one (the standalone composition always does), and `Environment::getEnvironment()` (the table under "Environment") otherwise. In `dev` and `prod` it adds nothing, and the id does not exist.
- The pass has Symfony's two phases. In `TYPE_BEFORE_REMOVING` at -32 (`TestServiceContainerPass::PRIORITY`) it defines the public id `test.service_container` (`TestServiceContainerPass::ID`), a `ServiceLocator` of every private definition and private alias, each a weak reference (`IGNORE_ON_UNINITIALIZED_REFERENCE`); an alias entry points at the definition its chain ends on, because the removing passes drop private aliases. In `TYPE_AFTER_REMOVING` it keeps only the entries whose definition is still in the container, with a plain reference. The weak references keep no service alive, so the locator never changes what the compile removes or inlines, and the test sees the services that survive removal.
- It holds on the compiled builder and on the dumped container.
- A plugin or adapter test reads a private service with `$container->get(TestServiceContainerPass::ID)->get($id)`. It never makes a service public for that, and never tags a test-only host entry.
- A module may not register the pass. Both phases are outside the window of "Component composition" (11 to 99 in `TYPE_BEFORE_OPTIMIZATION`), and the module loader refuses a module pass outside it, in the test environment too.

### Compiled and dumped container

- The container is compiled at most once per boot. A boot that loads the dumped class does not compile (FW-012).
- With a cache directory (the `cacheDirectory` and `debug` arguments of its constructor), the `ContainerFactory` dumps the compiled container with `PhpDumper` into a `ConfigCache`. The file name carries the environment, the debug flag and a hash of the bootstrap (its class and `platform()`) and the discovery scope (project root, namespace and source directory), so a `dev` and a `prod` container, or two bootstraps sharing a cache directory, never share a file, as Symfony keys its container by the kernel class. When the bootstrap does not set `kernel.debug`, the factory sets it from its own debug flag, so the parameter baked in the dump matches the key. With debug on, the builder tracks resources, the bootstrap included (`addObjectResource()`, as Symfony's kernel tracks itself), so the cache refreshes when a source file or the bootstrap changes. With debug off, the cache is trusted until it is cleared.
- Each dump salts its lazy proxy dumper with the dumped container class, as `PhpDumper`'s own default proxy dumper does. On PHP 8.3 the ghost class of a lazy service is named from that salt, the service class and its proxy tags, and is declared in the dump without a guard, so an unsalted name would collide when a second container is dumped in the same process. On 8.4 and later Symfony uses native lazy objects and generates no ghost class.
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

- `getFacadeAccessor()` is `public static` (from `FacadeInterface`).
- A facade opts out of the instance cache as in Laravel, by redeclaring `protected static bool $cached = false;`. The cache flag belongs to each facade class; there is no global switch.

**Swap mechanism.** For every facade accessor id, `Middag\Framework\Kernel\Facade\FacadeSwapPass` does two things:

1. When the accessor id is a definition, the pass moves that definition, with all its tags, to the private id `.middag.facade.inner.<id>` and leaves the accessor id as an alias to it. When the accessor id is already an alias, nothing moves. Either way, the swap decorator always decorates an alias, and the real service keeps its tags (`kernel.reset` included).
2. It registers the decorator:

```php
$container->register($id.'.swappable', $class)
    ->setDecoratedService($id, null, \PHP_INT_MIN)   // outermost: applied after every other decorator
    ->setShared(false)
    ->setFactory([new Reference('middag.facade_swaps'), 'resolve'])
    ->setArguments([$id, new ServiceClosureArgument(new Reference('.inner'))]);
```

A synthetic accessor cannot be decorated. `FacadeSwapPass` fails the compile with a `LogicException` that names the id and says a synthetic service cannot be a facade accessor.

`middag.facade_swaps` is an `@internal` `FacadeSwapRegistry`, a map of overrides from accessor id to instance. `FacadeSwapPass` registers it, tags it `middag.host_entry` (so the visibility pass publishes it) and gives it the list of accessor ids with their types:

- `swap($id, $instance)` refuses an id that is not a registered accessor (`LogicException`: "not a registered accessor") and an instance of another type when the accessor names a class or an interface (`InvalidArgumentException`). The checks live in the registry, so the facade and a direct call to the registry obey the same rules.
- `resolve($id, $inner)` returns the override when there is one, and otherwise `$inner()`, the original shared service.

Because the decorator is not shared, every resolution of the accessor runs the factory. Because it replaces the accessor id itself, every path that resolves that id goes through it, with no consulting code of its own:

- the facade root;
- access by id (an adapter's `Kernel::get()`, a host entry, a `ServiceLocator` entry, a base controller's `container()`);
- an action argument resolved by Symfony's `ServiceValueResolver`, so no framework value resolver is needed;
- constructor injection of a service that is built after the swap. This fourth path is a consequence of the rebind, not a separate feature: it is what Laravel's `$app->instance()` does for any later resolution.

Two kinds of consumer are not reached:

- injection by another id of the same service (the concrete class id behind an interface accessor), as in Laravel, where `instance()` binds one abstract;
- a consumer collected by tag (an event listener, a hook register, a message handler). The tag sits on the real service, so the collecting pass references the real service and not the accessor.

Without a swap, the accessor resolves to the same shared instance on every call. The extra factory call is measured by `get()` of a swappable accessor against a plain one (PHP 8.4, no Xdebug, both Symfony lines): about 0.2 to 3.2 µs on the in-memory builder and 0.04 to 0.3 µs on the dumped container. Hot paths therefore use injection or the cached facade root, which pays nothing. A production host passes a cache directory so it runs the dumped container.

**Swap semantics.**

- `swap($instance)` stores the instance in the facade's cache. When the slot has a container, it also registers the instance with the registry. Every later resolution of the accessor returns it, as after Laravel's `$app->instance()`.
- An object built before the swap keeps the instance it received, as in Laravel.
- A shared service first built while the swap is active receives the swapped instance and keeps it for the life of the container, also after the swap is cleared. A test that reuses a container resolves such consumers before the swap, or rebuilds the container. To change a dependency that is already injected, a test replaces the definition before the compile, as in Symfony, or swaps the accessor before the consumer is built.
- `clearResolvedInstance(?string $name = null)` drops the cached instance and the override of that accessor (the facade's own accessor when `$name` is null). It restores the accessor: the facade, access by id, action arguments and services built after the clear return the original. It does not restore consumers built meanwhile.
- `clearResolvedInstances()` does the same for every accessor that this slot resolved or swapped, and only those. An override made directly on the registry does not update a facade's cached instance.
- With no container in the slot, `swap()` only fills the facade cache, as Laravel does without `$app`.
- The registry is a service of the container. `Container::reset()` rebuilds it, so the overrides are gone while the facade caches still hold the swapped instances. Whoever calls `Container::reset()` also calls `clearResolvedInstances()` on each slot bound to that container. `ContainerFactory::reset()` discards its container and, for each slot it bound, calls `clearResolvedInstances()` and then `setFacadeContainer(null)`.

**Where swap rules live.** Every rule about which accessors can be swapped, and when, lives in two places: `FacadeSwapPass` (which accessors get a decorator) and `FacadeSwapRegistry::swap()` (which swaps are accepted). Binding a container to a slot lives in `setFacadeContainer()`. `AbstractFacade::swap()` only delegates. The rules are these, as in Laravel:

- a swap works in every environment, `prod` included;
- the worker does not drop overrides between messages; an override lives until it is cleared or the container is discarded;
- there is no list of protected services: every facade accessor is swappable;
- `setFacadeContainer()` with another container on a slot that already holds one replaces it and logs a warning (see below); it never throws.

**Binding a slot.** `setFacadeContainer($container)` binds the container to the slot of the calling facade base, as Laravel's `Facade::setFacadeApplication()` does. When the slot already holds a different container, it:

1. logs a warning naming the slot and both container classes through the `Psr\Log\LoggerInterface` of the new container and through that of the previous one, so the plugin that lost the slot learns it from its own log; when a container has no logger, or reading it throws, the warning goes to the framework's `ErrorLogFallbackLogger`, and the binding never throws;
2. clears the slot as `clearResolvedInstances()` does: its cached instances, and the swaps made through it, which leave the registry of the previous container;
3. binds the new container.

`FrameworkDefaults` tags the logger `middag.host_entry`, so it is readable by id. Binding the same container again, or `null`, clears nothing and logs nothing; a caller that unbinds calls `clearResolvedInstances()` first.

**Magic calls.** `__callStatic()` forwards to a public method of the root. A method that is missing or not public goes to the root's `__call()` when it has one. Without `__call()`, it throws `BadMethodCallException`, never a visibility `Error`.

**Slot per facade base.** The container and the instance cache are kept per slot, keyed by `facadeSlot()`:

- the default slot is `AbstractFacade::class`, shared by every facade that does not override `facadeSlot()`; it is for the standalone runtime only, and a host plugin never uses it;
- a plugin with its own kernel declares an abstract base whose `facadeSlot()` returns its own class, and calls `PluginFacade::setFacadeContainer($container)` at boot. A slot is the name of the plugin's own class, so two plugins cannot share one by accident. `ContainerFactory::build()` takes `?string $facadeBase = null`, the plugin's facade base; null is the default slot and is for the standalone runtime only. With a base, `build()` binds and `reset()` clears that slot, never the default one, and sets the container parameter `middag.facade_base` (`FacadeSwapPass::FACADE_BASE_PARAMETER`, `@api`). When the parameter is set, `FacadeSwapPass` refuses (FW-016) at the compile every facade class that reaches `KernelPasses::register()`, discovered or from `FrameworkDefaults::register()`, whose slot is not the base: the default one or another plugin's, named in the message. The value must be an existing class whose `slotOf()` is itself, or the build is refused with a message that names the parameter. The host that builds its own builder sets the parameter; without it, no slot is checked. A base whose `slotOf()` is not the base itself, such as one that extends another plugin's base without declaring `facadeSlot()`, is refused, so two plugins cannot share a slot by inheritance either. It reads each slot with the public static `AbstractFacade::slotOf(string $facadeClass): string`, which calls the protected `facadeSlot()` from inside the base, so no reflection is needed. `FrameworkDefaults::register()` does not return `HookFacade` when the list already holds a subclass of it, so a plugin's `PluginHookFacade` replaces it; a `HookFacade` left alone is refused, so a host plugin whose container binds `HookManagerInterface` itself must declare its `PluginHookFacade`. The hook manager `FrameworkDefaults` binds by default does not bring `HookFacade` to a composition with a facade base, so such a plugin is not made to declare a hook facade only because the default exists; it reaches the hooks by injection, or through its own `PluginHookFacade`. A host that builds its own `ContainerBuilder` binds its slot and sets `middag.facade_base` in its adapter's bootstrap, and the pass makes the check;
- `HookFacade` is not `final`. A plugin puts it in its own slot with `final class PluginHookFacade extends HookFacade { protected static function facadeSlot(): string { return PluginFacade::class; } }`.

Every host plugin boots its own kernel (Moodle and WordPress alike), so each declares its own slot. The default slot is for the standalone runtime, which runs one application per process.

The slot map (container and instance cache per slot) is the only static state of this record. It belongs to the closed list of static points in FW-016, and it is reset by `clearResolvedInstances()` followed by `setFacadeContainer(null)`.

**Loader.** The framework ships `FacadeLoaderInterface` and no concrete loader. The interface declares `getDefinitions(): array<string, class-string<FacadeInterface>>` (short name to class). A host implements it and passes the result to `KernelPasses::register()` before the compile. The key is the class's unqualified name as declared (`ReflectionClass::getShortName()`), compared byte for byte. Two different facade classes with the same key are refused with a `LogicException` that names both, when `getDefinitions()` runs and before `KernelPasses::register()`; a loader never keeps one of them in silence. The same class found twice is not a collision (FW-024, amendment of 2026-12-06).

### Controller bases

`Middag\Framework\Http\Controller\AbstractController` follows Symfony's `AbstractController`:

```php
abstract class AbstractController implements ControllerInterface, ServiceSubscriberInterface
{
    use ApiResponses;

    protected ?Psr\Container\ContainerInterface $container = null;

    #[Required]
    public function setContainer(Psr\Container\ContainerInterface $container): ?Psr\Container\ContainerInterface; // returns the previous one

    public static function getSubscribedServices(): array;

    final protected function container(): Psr\Container\ContainerInterface;   // LogicException without a container

    public function setRequest(Request $request): void;   // stores it, then calls initializeRequest()
    protected function initializeRequest(): void;          // per-request hook for host bases; the generic base has no preHandle()
    protected function generateUrl(string $route, array $parameters = [], int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): string;
    protected function redirectToRoute(string $route, array $parameters = [], int $status = 302): RedirectResponse;
    protected function createNotFoundException(string $message = 'Not Found', ?\Throwable $previous = null): NotFoundHttpException;
    protected function flash(string $type, mixed $message): void;   // LogicException without a session, as Symfony's addFlash()
}
```

- `ServiceDiscovery` autoconfigures `ServiceSubscriberInterface` with the `container.service_subscriber` tag. Symfony's `RegisterServiceSubscribersPass` and `ResolveServiceSubscribersPass` then inject a locator that holds only the subscribed ids.
- `getSubscribedServices()` of the base returns exactly these optional entries, keyed by class name:

  | Id | Read by |
  |---|---|
  | `'?'.Symfony\Component\Routing\Generator\UrlGeneratorInterface::class` | `generateUrl()`, `redirectToRoute()` |
  | `'?'.Symfony\Component\HttpFoundation\RequestStack::class` | `flash()`: it adds to the flash bag of the current request's session, as Symfony's `addFlash()` does through `request_stack` |

  `flash()` throws a `LogicException`, as Symfony's `addFlash()` does, when `RequestStack` is not available in the locator, when the current request has no session, or when the session is not a `FlashBagAwareSessionInterface`. A stateless host that never uses `flash()` needs neither.

  A helper never reads an id that is not subscribed. A subclass extends the list with `array_merge(parent::getSubscribedServices(), [...])`.
- `container()` returns the subscribed locator. When no container was set, it throws a `LogicException` that says the controller was built outside the resolver and was not registered as a service subscriber. It is `final`. Host bases and plugin controllers use only `container()`. They never read the `$container` property.
- `redirectToRoute()` and `generateUrl()` throw `RouteNotFoundException` for an unknown route, and a `LogicException` when no URL generator is subscribed. They never return an empty URL.
- The controller resolver (FW-001) runs the same check as FrameworkBundle's `ControllerResolver::instantiateController()`: a controller base built without a container is a `LogicException`.
- The other helpers of the base (`response()`, `isJson()`, `jsonResponse()`, `redirect()`, `redirectBack()` and the Inertia helpers) read no container entry. FW-005, FW-006 and FW-014 describe them.
- `ApiResponses` is a trait of the base: `errorResponse()`, `created()`, `noContent()`, `notFound()`, `forbidden()` and `unauthorized()`.
- Host rule: a host base (Moodle) inherits `container()` and does not redeclare it. A host base never declares a `private` `container()` (WordPress).

### Component composition

A component composes on the same `ContainerBuilder`, as bundles do in Symfony. There is no second container.

- `AbstractModule` has two hooks with the names and the order of Symfony's bundle hooks:
  - `getContainerExtension(): ?ExtensionInterface`, null by default;
  - `build(ContainerBuilder $container): void`, empty by default, where a module adds compiler passes and autoconfiguration.
- Before the compile, the module loader takes modules in dependency order. For each one, it:
  1. registers the extension with `registerExtension()`;
  2. calls `loadFromExtension($alias, [])` when no configuration was given, so the extension loads with no config, as Symfony's kernel does;
  3. calls `build()`.
- After the compile, `register()` and `boot()` keep their place in the boot sequence (FW-012).
- A module never adds a binding after the compile.
- A compiler pass that a module or the component registers to tag services for a framework pass (`controller.service_arguments`, `messenger.message_handler`, `controller.argument_value_resolver`, `middag.recurring_command`, message tags) uses a priority from 11 to 99 in `TYPE_BEFORE_OPTIMIZATION`: below Symfony's autoconfiguration at 100, and above the framework's tag consumers, which run at 10 (`MessageRoutingPass`, `RecurringCommandPass`, FW-008) and at 0 (`AccessConfigurationPass`, `MessengerPass`, `AddScheduleMessengerPass`, `RegisterControllerArgumentLocatorsPass`, `ControllerArgumentValueResolverPass`). A pass at 10 or below would run after a consumer reads the tags, and the tag would be skipped without an error.

## Symfony/Laravel reference

| Behaviour | Reference (7.4: `symfony/*` v7.4.25; 8.1: `symfony/*` v8.1.13) |
|---|---|
| Compiled builder refuses `set()` on a non-synthetic definition | DI `ContainerBuilder.php` 7.4 `:538-548`; 8.1 `:536-546` |
| Dumped container: `set()` refuses private (7.4 `:159`, 8.1 `:160`) and initialized (7.4 `:162`, 8.1 `:163`) services; on an alias it only drops the alias (7.4 `:165`, 8.1 `:166`) | DI `Container.php` 7.4 `:140-176`; 8.1 `:141-177` |
| `Container::reset()` drops every built service | DI `Container.php` 7.4 `:279`; 8.1 `:280` |
| Decoration of an alias, `.inner` renaming, decorator alias inherits the public flag | DI `Compiler/DecoratorServicePass.php` 7.4 `:59`, `:71-74`, `:115`, `:125`; 8.1 `:63`, `:76-79`, `:119`, `:129` |
| Decorating a synthetic service is refused | DI `Compiler/DecoratorServicePass.php` 7.4 `:93`; 8.1 `:98` |
| Role tags move to the decorator, except the behaviour list | DI `Compiler/DecoratorServicePass.php` 7.4 `:47-49`, `:103`; 8.1 `:51-53`, `:107` |
| The behaviour list parameter is removed before decoration runs | DI `Compiler/ResolveInstanceofConditionalsPass.php` 7.4 `:37-46`, 8.1 `:38-47`; `Compiler/PassConfig.php` 7.4 `:49` before `:69`, 8.1 `:49` before `:70` |
| `setDecoratedService()` priority, `setShared()`, `setFactory()` | DI `Definition.php` 7.4 `:136`, `:530`, `:101`; 8.1 `:143`, `:537`, `:108` |
| Closure argument to the inner service | DI `Argument/ServiceClosureArgument.php` 7.4 and 8.1 `:21` |
| Action arguments from the controller locator; controllers made public | HttpKernel `DependencyInjection/RegisterControllerArgumentLocatorsPass.php` 7.4 and 8.1 `:54`, `:56`; `Controller/ArgumentResolver/ServiceValueResolver.php` 7.4 and 8.1 `:33` |
| Pass priorities: Symfony's before-optimization passes at 100; `findDefinition()` follows aliases | DI `Compiler/PassConfig.php` 7.4 and 8.1 `:43-45`; `ContainerBuilder.php` `findDefinition()` 7.4 `:1066`, 8.1 `:1064` |
| Resettable services collected by tag | 7.4 HttpKernel `DependencyInjection/ResettableServicePass.php` `:34`; 8.1 moved to DI `Compiler/ResettableServicePass.php` `:35`, and the HttpKernel class is deprecated (`:16`) |
| Discovery of a resource | DI `Loader/FileLoader.php` `registerClasses()` 7.4 `:120`, 8.1 `:128`; `#[Exclude]` 7.4 `:164`, 8.1 `:165`; `#[When]`/`#[WhenNot]` 7.4 `:170-171`, 8.1 `:171-172`; private aliases for single implementations 7.4 `:260`, 8.1 `:275` |
| Resource tracking switch | DI `ContainerBuilder.php` `setResourceTracking()` 7.4 `:184`, 8.1 `:186` |
| Symfony's `#[Lazy]` read by autoconfiguration | DI `Attribute/Lazy.php` 7.4 and 8.1 `:15`; `Compiler/RegisterAutoconfigureAttributesPass.php` 7.4 and 8.1 `:48` |
| Locators | DI `Compiler/ServiceLocatorTagPass.php` `register()` 7.4 and 8.1 `:112` |
| Dump into a config cache | DI `Dumper/PhpDumper.php` `dump()` 7.4 `:131`, 8.1 `:133`; HttpKernel `Kernel.php` 7.4 `:420-426`, `:709`; 8.1 moved to DI `Kernel/KernelTrait.php` `:120`, `:359`, `:470` |
| Service subscribers | Contracts `ServiceSubscriberInterface.php` v3.8.1 `:31`, `:61`; DI `Compiler/RegisterServiceSubscribersPass.php` 7.4 and 8.1 `:38`, `:131-133`; `Compiler/ResolveServiceSubscribersPass.php` 7.4 and 8.1 `:32`, `:43-45` |
| Controller base container and subscribed ids; `addFlash()` throws without a session | FrameworkBundle `Controller/AbstractController.php` 7.4 `:59-72`, `:183-196`; 8.1 `:61-74`, `:185-198`; `Controller/ControllerResolver.php` 7.4 and 8.1 `:28-32` |
| Bundle hooks | 7.4 HttpKernel `Bundle/Bundle.php` `build()` `:54`, `getContainerExtension()` `:63`; 8.1 moved to DI `Kernel/BundleInterface.php` `:38`, `:43` and `Kernel/AbstractBundle.php` `:47`, `:63` |
| Kernel registers each bundle extension, then calls `build()` | 7.4 HttpKernel `Kernel.php` `:662-663`, `:672`, `:682`; 8.1 DI `Kernel/KernelTrait.php` `:318-319`, `:330`, `:341` |
| Extensions loaded without config | `ContainerBuilder::loadFromExtension()` 7.4 `:487`, 8.1 `:485`; 7.4 HttpKernel `DependencyInjection/MergeExtensionConfigurationPass.php` `:27-41`; 8.1 the same logic moved to DI `Compiler/MergeExtensionConfigurationPass.php` `:38-50`, and the HttpKernel class is deprecated (`:16`) |
| Laravel swap | `illuminate/support` v13.45.0 `Facades/Facade.php`: `$cached` `:40`, `swap()` `:182-189`, `resolveFacadeInstance()` `:232-246`, `clearResolvedInstance()` `:253-256`, `clearResolvedInstances()` `:263`, `setFacadeApplication()` `:342`; `illuminate/container` v13.45.0 `Container.php` `instance()` `:604`, `rebound()` `:744` |

The swap mechanism was run against both lines, on the compiled builder and on the dumped container, with these results:

- an accessor that is a definition and one that is an alias both swap;
- after a swap, access by id, a locator built before the swap, a service subscriber's locator, an action argument through `ServiceValueResolver` and a shared service first built during the swap all return the swapped instance;
- injection by the concrete id behind an alias accessor keeps the original;
- clearing returns the same shared original by id, while the shared service built during the swap keeps the swapped instance;
- `kernel.reset` still reaches the real service through `ResettableServicePass`;
- swaps of an unregistered id or of a wrong type are refused;
- `Container::reset()` drops the overrides;
- a user decorator on the accessor still applies, and the swap wins over it, on both containers;
- a synthetic accessor is refused at compile.

An earlier run measured the cost quoted above, and showed `set()` failing on the compiled builder and only rebinding `get()` by id on the dumped container.

## Deliberate exceptions

- **`test.service_container` reads private services only.** Symfony's FrameworkBundle gives that id a `TestContainer`, which also resolves public services and has `set()` to replace a private one; its private-only locator is `test.private_services_locator`. Here the id holds a `ServiceLocator` of the private services that survive removal, the semantics of `test.private_services_locator`. A test reads a public service from the container itself, and replaces a service by building its own container or through a facade swap, so `set()` has no use here, and renaming the id would break the tests of every consumer for no behaviour. Hidden ids, those that start with `.`, are left out, as Symfony leaves them out.

- **The swap is limited to facade accessors.** Laravel's `instance()` rebinds any binding. Here only accessor ids are swappable. Decorating every service would make every service non-shared at the outer layer, and swapping an arbitrary private id would bypass the compile-time wiring that FW-012 freezes.
- **Injection by another id is not reached.** The swap rebinds the accessor id only. A consumer wired to the concrete class behind an interface accessor keeps the original, as with Laravel's `instance()` on one abstract.
- **`clearResolvedInstance()` also restores the accessor in the container.** In Laravel it only clears the facade cache, and the swapped binding stays until the application is rebuilt for the next test. Here a container can outlive a test, so clearing restores the accessor. Consumers built during the swap are not rebuilt.
- **`swap()` checks the type** of the instance against a class or interface accessor. Laravel accepts any value.
- **`getFacadeAccessor()` is `public static`** (from `FacadeInterface`), so the passes and host loaders can read it without reflection. In Laravel it is protected.
- **No `disableCache()` or `enableCache()`.** They were one mutable flag for every facade at runtime. Laravel's per-facade `$cached` property covers the same need without global state.
- **A slot that is already bound is cleared, replaced and logged.** Laravel's `setFacadeApplication()` replaces the application in silence and keeps the resolved instances, because a process has one application. Here a slot can see a second container, and keeping the cache would make its facades keep returning instances of the old container, so the slot is cleared before the new container is bound. Here a second kernel binding the same slot is the typical mistake of a host plugin (Moodle or WordPress) that forgot its own `facadeSlot()`, so the replacement is logged; it does not throw, so a host that rebinds on purpose (a test, a long-running worker that rebuilds its kernel) keeps working.
- **No `reset()`.** It equals `clearResolvedInstances()` followed by `setFacadeContainer(null)`, and Laravel has no such method.
- **No Mockery helpers** (`shouldReceive()`, `spy()`, `partialMock()`, `expects()`) and no `isFake()`: the framework does not depend on Mockery or on Laravel's `Fake` marker.
- **Magic calls never raise a visibility `Error`.** A missing or non-public method goes to the root's `__call()`, or throws `BadMethodCallException`.
- **Behaviour tags stay on the real service by moving it, not by the `container.behavior_describing_tags` parameter.** `ResolveInstanceofConditionalsPass` removes that parameter before `DecoratorServicePass` runs, in both lines, so a decorated definition hands `kernel.reset` to the non-shared decorator. Putting the parameter back with a later pass would work, but it is one global list that changes how every decorator in the container treats tags, including decorators the framework does not own. Decorating an alias keeps every tag on the real definition and touches only facade accessors.
- **`container()` is the framework's name.** Symfony's base exposes only the `$container` property. The framework keeps the property, makes it nullable so an unset container is never an uninitialized-property `Error`, and adds a `final` accessor that fails with a clear message.
- **Flash through `RequestStack`.** The base subscribes to `RequestStack` and not to a flash service, because Symfony keeps the flash bag in the session of the current request.
- **Module hooks keep the framework's names** (`AbstractModule`, not `Bundle`). `BundleInterface` moved from HttpKernel to DependencyInjection between 7.4 and 8.1, and Symfony's interface also carries `boot()`, `shutdown()`, `getPath()` and `setContainer()` with kernel semantics the framework does not have. The two hooks a module needs (`getContainerExtension()`, `build()`) keep Symfony's names, signatures and order.
- **Extensions load through `loadFromExtension($alias, [])`** and not through a merge pass subclass, because that pass changed packages between 7.4 and 8.1.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| Discovery by `registerClasses()`, `exclude` glob, `#[Exclude]`, `#[When('prod')]` | `tests/Kernel/ServiceDiscoveryTest` (`registersEveryClassOfTheResourceWithoutASuffixRule`, `theDefaultExcludeSkipsEntityDtoAndDomainModelAtAnyDepth`, `aCustomExcludeReplacesTheDefault`, `theExcludeAttributeSkipsAClass`, `whenProdRegistersOnlyInProd`, `aClassThatCannotBeAutowiredFailsTheCompileUntilItIsExcluded`) | coded |
| `staging` is built as `prod` and is not the production, said by the host or by a variable (amendment of 2026-12-28) | `tests/Shared/Util/EnvironmentTest` (`aSiteThatTheHostMarksAsStagingIsNotTheProduction`), `tests/Runtime/StandaloneEnvironmentTest` (`aStagingEnvironmentIsBuiltAsProductionAndIsNotTheProduction`) | coded |
| Production names in the log what it left out, once for each compile, and starts, also with a logger that fails (amendment of 2026-12-28) | `tests/Kernel/ServiceDiscoveryTest` (`productionNamesWhatItLeftOutAndTheOtherEnvironmentsNameNothing`, `productionStartsAndWritesOneLineForEachCompileWithWhatItLeftOut`, `aLoggerThatFailsDoesNotStopTheStart`) | coded |
| `config/services.php` loads after discovery and its definitions win | `tests/Kernel/ServiceDiscoveryTest` (`servicesFileWins`) | coded |
| Symfony's `#[Lazy]` honoured | `tests/Kernel/ServiceDiscoveryTest` (`lazy`) | coded |
| `dev`/`test`/`prod`, the host table, unknown value never matches `#[When]` | `tests/Kernel/EnvironmentNamesTest` | coded |
| Swap by facade and by id; built before keeps the original; built after receives the swapped instance | `tests/Kernel/Facade/AbstractFacadeSemanticsTest` (`aSwapReachesTheFacadeAndTheAccessById`, `aServiceBuiltBeforeTheSwapKeepsTheOriginal`, `aServiceBuiltAfterTheSwapReceivesTheFake`) | coded |
| A shared service built during the swap keeps it after the clear; the accessor is restored | `tests/Kernel/Facade/AbstractFacadeSemanticsTest` (`aSharedServiceBuiltDuringTheSwapKeepsTheFakeAfterTheClear`) | coded |
| Swap reaches an action argument through `ServiceValueResolver`, with no framework value resolver | `tests/Kernel/Facade/AbstractFacadeSemanticsTest` (`actionArgument`) | coded |
| Alias accessor swaps; injection by the concrete id is not reached | `tests/Kernel/Facade/AbstractFacadeSemanticsTest` (`anAccessorThatIsAnAliasIsSwappedByItsId`) | coded |
| Swap refuses an unregistered accessor ("not a registered accessor") and a wrong type, by facade and on the registry | `tests/Kernel/Facade/AbstractFacadeSemanticsTest` (`aSwapOfAnAccessorThatIsNotRegisteredIsRefused`, `aSwapWithAnInstanceOfAnotherTypeIsRefused`); `tests/Kernel/Facade/FacadeSwapPassTest` (`theRegistryRefusesAnUnregisteredAccessorAndAWrongType`) | coded |
| `swap()` with no container in the slot only fills the facade cache | `tests/Kernel/Facade/AbstractFacadeSemanticsTest` (`withoutAContainerASwapOnlyFillsTheFacade`) | coded |
| A facade with `$cached = false` resolves from the container on every call | `tests/Kernel/Facade/AbstractFacadeSemanticsTest` (`aFacadeThatIsNotCachedResolvesOnEveryCall`) | coded |
| `__callStatic()` to `__call()`, otherwise `BadMethodCallException` | `tests/Kernel/Facade/AbstractFacadeSemanticsTest` (`aMissingMethodReachesTheRootMagicCall`, `aNonPublicMethodWithoutMagicCallThrowsBadMethodCall`) | coded |
| `Container::reset()` plus `clearResolvedInstances()` leaves facade and id access in agreement | `tests/Kernel/Facade/AbstractFacadeSemanticsTest` (`aContainerResetWithTheSlotClearRestoresTheOriginalEverywhere`) | coded |
| A user decorator on the accessor still applies; the swap wins over it, compiled and dumped | `tests/Kernel/Facade/FacadeSwapPassTest` (`aUserDecoratorStillAppliesAndTheSwapWinsOverIt`) | coded |
| An accessor that names no service fails the compile; a synthetic accessor fails with its id | `tests/Kernel/Facade/FacadeSwapPassTest` (`anAccessorThatNamesNoServiceFailsTheCompile`); `tests/Kernel/Facade/AbstractFacadeSemanticsTest` (`aSyntheticAccessorIsRefusedAtCompile`) | coded |
| `kernel.reset` on an accessor still resets the real service | `tests/Kernel/Facade/AbstractFacadeSemanticsTest` (`theServicesResetterResetsTheRealServiceOfAnAccessor`, `theRealDefinitionOfAnAccessorKeepsItsTags`) | coded |
| Two dumped containers in one process with the same lazy service, from the same bootstrap or from two, both load and both services stay lazy; on 8.4+ the service is a native lazy instance of its own class | `tests/Kernel/DumpedLazyGhostTest` (`twoDumpsOfTheSameContainerLoadInOneProcess`, `twoContainersWithDifferentNamesLoadInOneProcess`, `onNativeLazyObjectsTheServiceIsALazyInstanceOfItsOwnClass`) | coded |
| Swap holds on the dumped container | `tests/Kernel/CachedContainerParityTest` (`aSwapHoldsOnTheDumpedContainer`, `aSwapOfAnAliasAccessorAndAUserDecoratorHoldOnTheDumpedContainer`) | coded |
| Slot per facade base; `PluginHookFacade` in a plugin slot; two kernels do not collide; `clearResolvedInstances()` limited to its slot | `tests/Kernel/Facade/FacadeSlotTest` | coded |
| An occupied slot logs a warning, is cleared (cache and swaps, which leave the previous registry) and gets the new container; the same container keeps the cache and the swap; the same container or null logs nothing | `tests/Kernel/Facade/FacadeSlotTest` (`anOccupiedSlotGetsTheNewContainerAndAWarning`, `aReplacedContainerLeavesNoInstanceOrSwapOfThePreviousOne`, `theSameContainerKeepsTheCacheAndTheSwap`, `theSameContainerOrNullLogsNothing`) | coded |
| `getDefinitions()` of a host loader feeds the accessor list | `tests/Kernel/Container/KernelPassesTest` (`hostLoader`) | coded |
| Private by default: a handler without injection is still found; route middleware resolves; the authenticator stays and a protected route answers 401; a module hook fires; `has()` of a discovered service is false from outside; `HookFacade::addAction()` and a component facade work in the standalone composition; swap still holds (facade, id, action argument); `container()` sees only subscribed ids | `tests/Kernel/PrivateByDefaultTest` | coded |
| Only the visibility pass makes services public (besides Symfony's controller pass); the registry is a host entry | `tests/Kernel/Container/HostVisibilityPassTest` | coded |
| An id listed in the visibility pass constructor is published, alias or definition; an unregistered one stays absent | `tests/Kernel/Container/HostVisibilityPassTest` (`anIdListedInTheConstructorIsPublishedWhetherAliasOrDefinition`) | coded |
| Any `setPublic()` argument other than `false`, and any `new Alias()` with a second argument other than `false`, in `src/` only in `HostVisibilityPass`, the synthetic definitions of `ContainerFactory` (listed by id) the one call of `FacadeSwapPass` that carries the visibility the swapped definition already had, and the test-only locator of `TestServiceContainerPass` (an allowlist by file and method) | `tests/Architecture/SetPublicOnlyInHostVisibilityPassTest` (`setPublicTrueAppearsOnlyInTheHostPassAndTheSynthetics`, `theScanSeesEveryFormThatCanMakeAnIdPublic`) | coded |
| Pass order: swap (-8), visibility (-16), resettable (-32), before decoration; accessor alias and registry are public; a module pass in the 11–99 window that tags an accessor or redefines it still gets the decorator, and a host entry it tags is published; a pass below -8 reads an accessor with `findDefinition()` | `tests/Kernel/Container/KernelPassesTest` (`order`) | coded |
| `ContainerFactory::reset()` clears and unbinds the one slot its build bound: a second `build()` without `reset()` is refused, and a refused build binds and records nothing | `tests/Kernel/ContainerFactoryLifecycleTest` (`resetDiscardsTheContainerAndClearsTheDefaultFacadeSlot`, `buildBindsTheGivenFacadeBase`, `aSecondBuildWithoutResetThrowsLifecycleViolation`, `aRefusedBuildLeavesTheSlotOfAnotherFactoryBound`) | coded |
| `flash()` throws `LogicException` without `RequestStack`, without a session or with a session that has no flash bag | `tests/Http/Controller/AbstractControllerTest` (`flashWithoutASessionThrowsALogicException`, `flashWithoutARequestStackThrowsALogicException`, `flashWithASessionThatHasNoFlashBagThrowsALogicException`) | coded |
| A listener, hook or handler collected by tag is not reached by a swap of its accessor | `tests/Kernel/Facade/FacadeSwapPassTest` (`aConsumerCollectedByTagIsNotReachedByASwap`) | coded |
| A host-built `ContainerBuilder` gets the same passes | `tests/Kernel/Container/KernelPassesTest` (`aHostBuiltBuilderGetsTheSamePasses`) | coded |
| Dumped container resolves the same public ids as the in-memory one; file keyed by environment, debug flag, bootstrap class and platform, and discovery scope, so two bootstraps (different platform, or the same platform with another class) never share a dump; in debug an edit of the bootstrap file recompiles and without debug the dump is trusted; no resource tracking without a cache directory | `tests/Kernel/CachedContainerParityTest` (`theDumpFileIsKeyedByEnvironmentAndDebugAndALaterBootDoesNotCompile`, `twoBootstrapsSharingACacheDirectoryWithoutDiscoveryNeverShareADump`, `twoBootstrapClassesOfTheSamePlatformSharingACacheDirectoryNeverShareADump`, `inDebugAChangedBootstrapRecompilesAndWithoutDebugItDoesNot`, `withoutACacheDirectoryResourcesAreNotTracked`) | coded |
| Controller base: subscribed ids only, `LogicException` without a container, `redirectToRoute()` throws on an unknown route | `tests/Http/Controller/ControllerServiceSubscriberTest`; `tests/Http/Controller/AbstractControllerTest` (`generateUrlAndRedirectToRouteThrowRouteNotFoundForAnUnknownName`) | coded |
| Module extension loaded without config; module compiler pass runs | `tests/Kernel/Module/ModuleCompositionTest` | coded |
| A module pass at 11 or 99 that tags a controller and a recurring command is seen by the framework consumers, registered before or after them; registered after them, the same pass at 10 is not seen by the recurring command pass and at 0 by neither consumer | `tests/Kernel/Module/ModuleCompositionTest` (`modulePassPriorityWindow`) | coded |
| The test-services locator is present only in the test environment, resolves a private service on the compiled and the dumped container and keeps no removed service alive, is absent in prod, and a module that registers it is still refused by the pass window | `tests/Kernel/Container/TestServiceContainerPassTest` (`theLocatorIsPresentOnlyInTheTestEnvironment`, `theLocatorResolvesAPrivateService`, `theLocatorIsAbsentInProd`, `theModulePassWindowStillRefusesAComponentPass`) | coded |
| The test-services locator follows the container's `kernel.environment` over `MIDDAG_ENV` | tests/Kernel/Container/TestServiceContainerPassTest (`theLocatorFollowsTheKernelEnvironmentOverTheProcessSignal`) | coded |
| An occupied slot warns in the logger of the new container and in that of the previous one | `tests/Kernel/Facade/FacadeSlotTest` (`theWarningReachesBothContainers`) | coded |
| Discovery reads `classes/` through `sourceDirectory`, from `ContainerFactory::build()` too, with `exclude` relative to it; it loads `config/services.php` only when it exists; it fails loudly for a missing source directory, for an absolute path or `..`, and for a missing namespace that `composer.json` cannot give | `tests/Kernel/ServiceDiscoveryTest` (`sourceDirectoryClassesIsDiscovered`, `buildPassesTheSourceDirectory`, `theExcludeIsRelativeToTheSourceDirectory`, `aMissingSourceDirectoryFails`, `anAbsoluteOrParentSourceDirectoryIsRefused`, `aSourceDirectoryWithoutPsr4NeedsTheNamespace`) | coded |
| `slotOf()` reads the slot of any facade class; `build()` with a facade base binds and resets that slot and refuses `HookFacade` and any other class on another slot, the default one or another plugin's; a base that inherits another slot is refused; a `HookFacade` subclass replaces the default one; a dump made without the base is not reused with it | `tests/Kernel/Facade/FacadeSlotTest` (`slotOfReadsTheDeclaredSlot`), `tests/Kernel/ContainerFactoryLifecycleTest` (`buildBindsTheGivenFacadeBase`, `aClassOnTheDefaultSlotIsRefusedWithAFacadeBase`, `anyFacadeOnTheDefaultSlotIsRefusedWithAFacadeBase`, `aFacadeOnAnotherComponentsSlotIsRefusedNamingBothSlots`, `aFacadeBaseThatInheritsAnotherSlotIsRefused`, `aHookFacadeSubclassReplacesTheDefaultOne`), `tests/Kernel/CachedContainerParityTest` (`aDumpMadeWithoutAFacadeBaseIsNotReusedByABuildWithOne`) | coded |
| `middag.facade_base` on a hand-built builder refuses a facade on another slot, the default one included, and accepts the component's slot; without the parameter nothing is checked; a value that names no facade base is refused at the build; `ContainerFactory::build()` sets it only with a base | `tests/Kernel/Facade/FacadeBaseParameterTest` | coded |
| `Environment::reportHostHint()` feeds `getEnvironment()` after the constant and the variables, and `Environment::reset()` clears it | `tests/Shared/Util/EnvironmentHostHintTest` (FW-016) | coded |
| An occupied slot whose new container has no logger, or whose logger throws, warns through the fallback and does not throw | `tests/Kernel/Facade/FacadeSlotTest` (`withoutALoggerTheWarningGoesToThePhpErrorLog`, `aFailingLoggerNeverStopsTheSwitch`) | coded |
| The test-services locator leaves out hidden ids (`.`-prefixed definitions and aliases) | `tests/Kernel/Container/TestServiceContainerPassTest` (`aHiddenIdIsLeftOutAsSymfonyLeavesItOut`) | coded |

The clauses below run in a host adapter, so their tests live in each adapter's repository and not in this table, which lists only tests of this repository. The adapter release that ships the host side carries them.

- A host adapter whose container binds `HookManagerInterface` without a `HookFacade` subclass is refused at boot. Tests: adapter tests `aHookFacadeWithoutSubclassIsRefusedAtBoot` (FW-016).

## Consumer impact

- **middag-io/moodle:**
  - its own `Runtime\Facade\AbstractFacade` and the override map in `Kernel::get()`/`Kernel::swap()` are removed; each Moodle plugin declares an abstract facade base that extends the framework's `AbstractFacade` with its own `facadeSlot()`, and a `HookFacade` subclass in that slot;
  - its uses of `disableCache()`/`enableCache()` move to `$cached` on the facade class, and its uses of `getService()` to `container()->get()` with the id subscribed;
  - `Environment::isDevelopment()` and the `development`/`testing`/`production` names give way to `dev`/`test`/`prod`; the adapter reports only the raw Moodle hint, and the mapping is the framework's;
  - the `setBuilder` path calls `KernelPasses::register()` with its `FacadeLoader::getDefinitions()`;
  - ids that Moodle callbacks read by id are tagged `middag.host_entry`;
  - its controller base inherits `container()` and drops its own; `preHandle()`, which runs after the access gate, belongs to its `MoodleControllerInterface` (FW-014), not to the generic base.
- **middag-io/wordpress:**
  - each plugin declares its facade base with its own `facadeSlot()` and, when its container binds `HookManagerInterface`, a `PluginHookFacade` (the same rule as Moodle);
  - the private `container()` of `AbstractWpController` is removed, and its use of `getService()` moves to `container()->get()`;
  - the adapter reports the raw `wp_get_environment_type()` value;
  - the adapter implements `FacadeLoaderInterface` or passes the plugin's facade classes to `KernelPasses::register()`;
  - hook callbacks that resolve by id are tagged `middag.host_entry`.
- **Component and adapter tests:** a test that read a private service by making it public, or by tagging it `middag.host_entry` for the test only, reads it through `test.service_container` instead.
- **Demo:**
  - its uses of `getService()` move to injection or `container()->get()`, and its use of the framework's `#[Lazy]` moves to Symfony's `#[Lazy]`;
  - `domain/` uses Symfony DI attributes and no facade slot of its own;
  - each target composes its modules through `getContainerExtension()` and `build()`;
  - tests swap through facades before building consumers, or replace definitions before the compile.
- **Boilerplates:**
  - both replace `getService()` with injection or `container()->get()`, and use the `dev`/`test`/`prod` names of `Environment`;
  - the Moodle boilerplate ships its own facade base with `facadeSlot()` and a `PluginHookFacade`, as the WordPress one does;
  - the WordPress boilerplate ships the plugin facade base and the `PluginHookFacade` pattern;
  - both use `exclude` for `Entity`, `Dto` and `Domain/Model`, and never rely on a public service they did not tag.
