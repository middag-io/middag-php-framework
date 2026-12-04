---
title: 'Static state as a bounded exception'
status: accepted
date: 2026-11-04
last-updated: 2026-12-04
lang: en
domains: [framework, kernel]
deciders: [leadership]
decision: 'State is per instance. Static mutable state is a closed, named list of points, each with a reset or override seam; an architecture test fails on any new static point; multi-kernel hosts scope the points that matter with a slot per product.'
related: [FW-001, FW-006, FW-007, FW-012, FW-013, FW-015, FW-021, FW-022, FW-023, FW-024, FW-025, middag-php-moodle:MDL-001, middag-php-wordpress:WP-002]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/explanation/architecture.md]
---

# FW-016: Static state as a bounded exception

## Context

Per-instance state keeps several plugins in one PHP process isolated from each other and keeps tests independent. Some call sites cannot receive injected services: host callbacks, helpers that adapters call, and the short static entry points that consumers use for convenience. The framework needs a rule that allows these without giving up isolation everywhere else.

A prose list of "categories" is not enough. A category such as "composition-root registries" admits any new `static` property that someone files under it, and a reviewer cannot tell whether the list is complete. Three facts make the rule urgent:

- **Hosts differ in kernel count.** Moodle runs one kernel per process, so one slot per kind of state is coherent there. WordPress runs one kernel per plugin, and several plugins can share a request. A slot that every plugin writes lets the last write win, and one plugin then reads another's container, Model connection or Model event dispatcher.
- **The framework classes are not prefixed.** Plugins in one process share the same `Middag\Framework\*` classes, so a static slot in the framework is shared by every product in the process.
- **Request-scoped state outlives the request.** The Inertia shared props are written on every request. In a long-running worker nothing clears them, and one request's flash messages, validation errors and CSRF token leak into the next.

The code today holds static mutable state in these places (checked with a grep for `static` property declarations and function-static variables over `src/`): the Inertia classes, the Model, the facade base, the host identity registry, the debug tracer, and three caches derived from code. The discovery pass also holds a pass-scoped alias holder in a static property of `Kernel/ServiceProvider`; `ServiceDiscovery` (FW-022) replaces that class and keeps the same value in an instance field, so it has no row below. Nothing prevents a fourth kind from appearing.

## Decision

State is per instance. Static mutable state exists only at the points in the closed list below. A point is a `static` property, in a class or in a trait, or a `static` variable inside a function or method. Class constants, `static function`, `static fn`, `static::`, `new static` and `static` return types are not state and are not points.

### The closed list

Each key is the path under `src/`, without `.php`, plus the member. The same keys are in `tests/Architecture/StaticSurfaceListTest`.

| Point (key) | Kind | Override seam | Reset seam |
|---|---|---|---|
| `Http/Inertia/InertiaAdapter::$urlGenerator` | A: boot slot | `InertiaAdapter::setUrlGenerator(Closure)`, `useUrlGenerator(UrlGeneratorInterface)` | `InertiaAdapter::reset()` |
| `Http/Inertia/InertiaFactory::$htmlBootstrap`, `Http/Inertia/InertiaFactory::$appId` | A: boot slot | `InertiaFactory::setHtmlBootstrap(Closure)`, `setAppId(string)` | `InertiaFactory::reset()` |
| `Http/Inertia/InertiaVersionManager::$manualVersion`, `Http/Inertia/InertiaVersionManager::$bundlePath` | A: boot slot | `InertiaVersionManager::setVersion(string)`, `setBundlePath(string)` | `InertiaVersionManager::reset()` |
| `Http/Inertia/InertiaManager::$shared` | B: request-scoped | `InertiaManager::share(string, mixed)` | `InertiaManager::flush()`, called by the kernel after every main request (see below) |
| `Persistence/OwnsModelSlot::$resolver`, `$castResolver`, `$castInstances`, `$dispatcher`, `$globalScopes`, `$listeners`, `$mutedEvents` (the Model connection, the cast container, the cast instance cache, the Model event dispatcher, the global scope registry, the listener wrappers added per class, and the counter of `withoutEvents()`) | A: boot slot | `Model::setConnection(ConnectionAdapterInterface)`, `setCastResolver(?ContainerInterface)`, `setEventDispatcher(?Psr\EventDispatcher\EventDispatcherInterface)`, `Model::addGlobalScope()`, the event registration helpers (FW-013), `Model::withoutEvents()` | `Model::unsetEventDispatcher()`, `Model::flushEventListeners()`, `Model::resetSlot()` (clears all seven) |
| `Kernel/Facade/AbstractFacade::$containers`, `Kernel/Facade/AbstractFacade::$instances` (the facade container slot per facade base, and its resolved-instance cache) | A: boot slot, keyed by slot | `AbstractFacade::setFacadeContainer(?ContainerInterface)`; on a slot that holds another container it warns, clears the slot and rebinds (FW-022) | `AbstractFacade::clearResolvedInstances()` then `AbstractFacade::setFacadeContainer(null)` |
| `Kernel/Facade/AbstractFacade::$cached` | D: declaration | a facade redeclares it as `false` to opt out of the instance cache | none: it is read, never assigned at run time |
| `Kernel/HostContext::$context` (the host identity registry) | A: boot slot | `HostContext::set(HostComponentContextInterface)` | `HostContext::reset()` |
| `Shared/Util/Debug::$logger`, `Shared/Util/Debug::$configReader`, `Shared/Util/Debug::$intrace` (the debug tracer runtime) | A: boot slot, plus a reentrancy guard | `Debug::setRuntime(LoggerInterface, Closure)` | `Debug::resetRuntime()` (also clears the guard) |
| `Http/Resolver/MethodParameterResolver::$cache` | C: derived cache | none | none |
| `Http/Serializer/SerializerFactory::$metadataFactory` | C: derived cache | none | none |
| `Http/Inertia/InertiaResponse::normalize()::$serializer` | C: derived cache | none | none |

The kinds:

- **A: boot slot.** The composition root writes it during boot. Nothing else writes it. It is process-wide unless the table says "keyed by slot".
- **B: request-scoped.** Request code writes it. The kernel clears it when the request ends.
- **C: derived cache.** The value is a pure function of its key (a reflected controller signature, serializer attribute metadata, a serializer built from fixed arguments). It is filled lazily and never written by a consumer, and a class definition cannot change inside a process. A reset seam would only add a way to see a stale or half-built cache, so there is none.
- **D: declaration.** A class-level switch that a subclass redeclares and no code assigns.

The service discovery and the container factory keep their pass state in instance fields. The list has no entry for them, and the architecture test keeps it that way.

A new point needs a new row here, a seam, and a row in the test list, in the same change. A listed class that leaves the framework leaves the list in the same change.

### The architecture test

`tests/Architecture/StaticSurfaceListTest` reads every file under `src/` with `token_get_all()` (through a test helper, `StaticSurfaceScanner`). A `static` token counts as state when the next significant tokens, after optional type tokens (`?`, `|`, `&`, names, `array`), are a variable. That covers `private static array $x`, `public static ?Closure $x`, trait properties and `static $x = null;` inside a function, and skips `static function`, `static fn`, `static::`, `new static` and `: static`. The test then:

1. fails when the scan finds a point that is not in the list, and names the file and the member;
2. fails when a listed point is not in `src/` any more, so the list cannot go stale;
3. fails when a listed seam is not a public static method of its class;
4. fails when a key of the list does not appear in this record;
5. runs the scan on a fixture directory with an unlisted static property and an unlisted function-static variable, and asserts that both are reported, so the test itself is shown to fail on a new point.

### Reset and request scope

- Symfony's `Symfony\Contracts\Service\ResetInterface` and the `kernel.reset` tag are the mechanism for per-request state. `Middag\Framework\Http\Inertia\InertiaSharedPropsResetter` implements `ResetInterface`, calls `InertiaManager::flush()`, and carries the `kernel.reset` tag (method `reset`). `KernelPasses::register()` (FW-022) adds Symfony's `ResettableServicePass` and defines `services_resetter`. FW-022 owns the pass; this record's consumers are the Inertia resetter and `HttpResetServicesListener` on `kernel.terminate`, and FW-008's Worker is the other one, between messages. The framework uses the class from `symfony/dependency-injection` when it exists (Symfony 8.1) and the `symfony/http-kernel` one otherwise (7.4).
- `Middag\Framework\Kernel\EventListener\HttpResetServicesListener` subscribes to `kernel.terminate` with priority `-1024`, so it runs after every other terminate listener. It calls `services_resetter->reset()`. FW-001 owns the listener table and carries its row. The class is never registered in a worker: the Worker resets services through Symfony's Messenger listener (FW-008).
- The kernel is `Symfony\Component\HttpKernel\HttpKernel` (FW-001), which already implements `TerminableInterface`; the framework ships no `terminate()` of its own. `HttpKernel::terminate(Request, Response): void` dispatches `Symfony\Component\HttpKernel\Event\TerminateEvent` on `kernel.terminate` through the container's `event_dispatcher` (FW-007). The entry point calls `HttpKernel::terminate($request, $response)` (FW-001) or `StandaloneApp::run()` (FW-025) after it has sent the response. `TerminateEvent` always reports a main request, so the listener needs no sub-request check.
- Symfony's own `Kernel` resets on the next `boot()` after a request. The framework has no `Kernel` boot cycle per request, so it resets when the request ends.
- Boot slots (kind A) are not reset by the kernel: they hold boot configuration that the next request needs.

### Moodle and WordPress

- **Moodle** runs one kernel per process, and its products are modules of that kernel. One slot of each kind is coherent: the facades use the default slot, and the Model, Inertia and `HostContext` points are written once at bootstrap.
- **WordPress** runs one kernel per plugin. Each product scopes the points that would collide:
  - **Facades:** the product declares its facade base with its own `facadeSlot()` (FW-022), so the container and the cache are its own.
  - **Model:** the framework's `Model` uses the trait `Middag\Framework\Persistence\OwnsModelSlot`, which declares the seven static members. The product declares `abstract class ProductModel extends Model { use OwnsModelSlot; }` and its models extend `ProductModel`. PHP gives each class that uses the trait its own storage, and the Model reads the members through `static::`, so `ProductModel::setConnection()` and `ProductModel::setEventDispatcher()` write the product's slot and never another plugin's.
  - **Inertia configuration:** it is process-wide and cannot be split by slot. The product that serves the request writes it at the start of the request, in its own `kernel.request` listener. One WordPress request is served by one product, so the last writer is always the product that is rendering.
  - **`HostContext`:** a product in a shared process never reads it. It injects its own `HostComponentContextInterface` through its container.
  - **Debug tracer:** diagnostics only. The last product that calls `setRuntime()` receives the trace output. A product that needs its own sink logs through its injected logger.

### Facades inside domain code

Facades are service locators and the type system cannot forbid them in domain code. Two rules do:

- **In the framework:** `tests/Architecture/NoFacadeInFrameworkCodeTest` scans `src/` with `token_get_all()`. Outside `src/Kernel/Facade/`, `src/Kernel/ContainerFactory.php` and `src/Kernel/FrameworkDefaults.php` (which registers the `HookFacade` accessor service), no file may use a name whose last segment ends in `Facade` in code. Comments and `use` statements are ignored, so a `@see` import is allowed and a `HookFacade::addAction()` call in a service is not.
- **In products:** each product keeps a rule of the same shape on its domain layer (an architecture test or a dependency-analysis layer rule that denies the domain layer any dependency on the facade classes). The framework cannot enforce it from outside, so the demo and the boilerplates ship it.

## Symfony/Laravel reference

| Behaviour | Reference (7.4: `symfony/*` v7.4.25; 8.1: `symfony/*` v8.1.13; `symfony/service-contracts` v3.8.1 in both; `laravel/framework` v13.45.0) |
|---|---|
| `ResetInterface`: return a service to its ready state for the next request in a process loop | `symfony/service-contracts` `ResetInterface.php` 7.4 and 8.1 `:28`, `:33` |
| `ServicesResetter` calls the reset method of every service tagged `kernel.reset` | HttpKernel `DependencyInjection/ServicesResetter.php` 7.4 `:25`, `reset()` `:37`; 8.1 moved to DI `ServicesResetter.php` `:23`, `reset()` `:36`, and the HttpKernel class is deprecated (`:16`) |
| `kernel.reset` tag, mandatory `method` attribute | 7.4 HttpKernel `DependencyInjection/ResettableServicePass.php` `:34`, `:39`; 8.1 DI `Compiler/ResettableServicePass.php` `:35`, `:45`; the 8.1 HttpKernel pass is deprecated (`:16`, `:21`) |
| Symfony resets services on the next `boot()` after a request, and `handle()` marks the reset (both the HTTP-cache path and the normal path); `terminate()` does not | 7.4 HttpKernel `Kernel.php` `boot()` `:105`, reset `:108-110`, `handle()` `:181`, marks `:194`, `:201`; 8.1 `Kernel.php` `boot()` `:66`, reset `:69-71`, `handle()` `:131`, marks `:144`, `:151` |
| `kernel.terminate`, dispatched once the response is sent through `HttpKernel::terminate()` | HttpKernel `KernelEvents.php` 7.4 and 8.1 `:111`; `HttpKernel.php` `terminate()` 7.4 `:111`, 8.1 `:114` |
| `TerminateEvent` is always a main request (so `isMainRequest()` is true), and `TerminableInterface` is what a kernel implements to be terminated | HttpKernel `Event/TerminateEvent.php` 7.4 and 8.1 `:22`, `:33`; `Event/KernelEvent.php` `isMainRequest()` 7.4 and 8.1 `:66-69`; `TerminableInterface.php` 7.4 and 8.1 `:24` |
| Laravel facade statics: application `$app` `:26`, resolved instances `$resolvedInstance` `:33`, opt-out flag `$cached` `:40`, `setFacadeApplication()` `:342`, `clearResolvedInstance()` `:253`, `clearResolvedInstances()` `:263` | `laravel/framework` `Illuminate/Support/Facades/Facade.php` |
| Laravel Model statics: connection resolver `$resolver` `:157`, event dispatcher `$dispatcher` `:164`; `setConnectionResolver()` `:2350`, `unsetConnectionResolver()` `:2360` | `Illuminate/Database/Eloquent/Model.php` |
| Laravel Model event dispatcher seam: `getEventDispatcher()` `:413`, `setEventDispatcher()` `:424`, `unsetEventDispatcher()` `:434` | `Illuminate/Database/Eloquent/Concerns/HasEvents.php` |

Symfony is not static-free either: `Request` keeps the trusted proxies, hosts and method override as statics (7.4 `http-foundation/Request.php` `:72`, `:82`, `:84`, set through `setTrustedProxies()` `:619`; 8.1 `:242`, `:252`, `:254`, `setTrustedProxies()` `:649`), and the serializer normalizers keep derived caches (`serializer/Normalizer/ObjectNormalizer.php` `$isReadableCache` `:41` and `$isWritableCache` `:42`; `GetSetMethodNormalizer.php` `$reflectionCache` `:41` and `$setterAccessibleCache` `:42`; the same lines in 7.4 and 8.1). Those are boot slots set through one named method and caches that are a pure function of the class, which are kinds A and C here. Symfony resets per-request services through the tag above. Laravel keeps the facade application and the Model resolver and dispatcher as statics that every subclass shares unless it redeclares them. This record keeps the Laravel names for the Model and facade seams and the Symfony mechanism for reset.

## Deliberate exceptions

- **There is a static list at all.** Symfony keeps very few (see the reference). Host callbacks, adapter helpers and Laravel-shaped entry points (facades, `Model::setConnection()`) cannot take injected services, and the demo's domain code uses them. The list is closed so that this stays a bounded exception.
- **Derived caches have no reset seam.** Their value is a pure function of the key, so a reset can only introduce a stale or half-built state.
- **`AbstractFacade::$cached` is listed although nothing assigns it.** It is a static declaration, and the test counts every one. Listing it is simpler than teaching the scanner to guess which statics are never written.
- **The Model slot is scoped by a trait, not by a container.** A container per product would change `new Post()` and every static call on a model. Laravel's answer is the same one, redeclaring the statics in a subclass, and the trait makes that one line and makes the seven members impossible to partly redeclare.
- **The Inertia configuration is not scoped by slot.** The page renderer reads it from static methods that `InertiaResponse` and the adapters call, and the Inertia protocol has no place to carry a product identity. Writing it at the start of the request, from the serving product, gives the same result without a second code path.
- **The debug tracer is last-writer-wins.** It is a diagnostics sink and has no effect on behaviour. A slot per product would put a lookup in a call that must stay cheap and must never throw.
- **Reset happens at `kernel.terminate`, not at the next boot as in Symfony.** The framework kernel is Symfony's `HttpKernel` and has no boot per request, and a terminate listener also clears the state in tests that call `terminate()`.
- **A reset after an uncaught fatal error does not happen.** A request that ends the process needs no reset, and a worker that survives an exception calls `terminate()` in a `finally`.
- **Model event semantics are not decided here.** This record owns where the Model event dispatcher lives, how a product scopes it and how it is reset. Cancelling an `-ing` event and delivery after commit are properties of the events themselves, and nothing in the slot depends on them.
- **No Laravel `Model::$booted` static.** Any further per-class registry is declared in `OwnsModelSlot` and added to this list in the same change, so it is scoped and reset with the other seven members.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| No static point in `src/` outside the closed list | `tests/Architecture/StaticSurfaceListTest` (`srcDeclaresNoStaticStateOutsideTheList`) | planned |
| A new static property or function-static variable fails the scan; `static::`, `new static` and `static fn` do not | `tests/Architecture/StaticSurfaceListTest` (`anUnlistedStaticPointFailsTheScan`, `lateStaticBindingIsNotState`) | planned |
| The list has no stale entry and every listed seam is a public static method | `tests/Architecture/StaticSurfaceListTest` (`everyListedPointStillExists`, `everyListedSeamExists`) | planned |
| Every key of the list is named in this record | `tests/Architecture/StaticSurfaceListTest` (`everyListedPointIsNamedInTheRecord`) | planned |
| No facade use inside framework code | `tests/Architecture/NoFacadeInFrameworkCodeTest` | planned |
| The host identity registry is a boot-time slot that can be read safely when unset, and resets | `tests/Kernel/HostContextTest` | coded |
| The hook registry is per instance | `tests/Kernel/Manager/HookManagerTest` (`testInstancesDoNotShareState`) | coded |
| The debug tracer runtime resets, including the reentrancy guard | `tests/Shared/Util/DebugTest` (`resetRuntimeClearsWiringSoTraceBecomesDisabled`, `traceExceptionGuardsAgainstReentrancy`) | coded |
| The Inertia shared props flush | `tests/Http/Inertia/InertiaManagerTest` (`flushClearsAllPreviouslySharedProps`) | coded |
| The Inertia adapter, factory and version manager have a public `reset()` that restores their defaults | `tests/Http/Inertia/InertiaStaticConfigResetTest` | planned |
| `terminate()` dispatches `kernel.terminate` once per request | `tests/Http/KernelTerminateTest` (FW-001) | planned |
| Shared props do not leak into the next request: the resetter flushes them and the terminate listener runs it after the other terminate listeners | `tests/Http/Inertia/InertiaSharedPropsResetTest`, `tests/Kernel/EventListener/HttpResetServicesListenerTest` | planned |
| Two product Model bases keep separate connection, cast container, cast cache, dispatcher, global scopes, listeners and mute counter (methods `scopesAndListenersStayPerSlot`, `counterIsPerSlot`, `resetSlotClearsEveryMember`); the default slot is untouched | `tests/Persistence/ModelSlotTest` | planned |
| The Model event dispatcher seam: set, unset, `resetSlot()` clears all seven members, `setCastResolver()` clears the cast cache | `tests/Persistence/ModelEventDispatcherSlotTest` | planned |
| A container-built cast is cached per class name and built once | `tests/Persistence/ModelCustomCastTest` (`containerBuiltCastIsCachedPerFqcnAndBuiltOnce`) | coded |
| Facade container and instance cache are kept per slot, and the two reset calls restore a slot | `tests/Kernel/Facade/FacadeSlotTest` | planned |

## Consumer impact

- **middag-io/moodle:**
  - one kernel per process, so the facades use the default slot and the Model, Inertia and `HostContext` points are written once at bootstrap;
  - its host-side statics (the kernel singleton, host entry points such as `Kernel::dispatch()`) are outside this list. It keeps its own list test of the same shape for them;
  - it calls `terminate()` on the framework kernel after it sends the response, so `services_resetter` runs and the shared props are flushed after every request.
- **middag-io/wordpress:**
  - each product declares its facade base with `facadeSlot()` and a `ProductModel` that uses `OwnsModelSlot`;
  - each product writes the Inertia configuration in a `kernel.request` listener, and never reads `HostContext`;
  - its adapter keeps its test that forbids static mutable state of its own.
- **Demo:**
  - `domain/` uses no facade and declares no static state;
  - each target shell sets up its slots, and the facade-in-domain rule runs on `domain/`.
- **Boilerplates:**
  - the Moodle boilerplate uses the default slots;
  - the WordPress boilerplate ships `ProductFacade`, `ProductHookFacade`, `ProductModel` with `OwnsModelSlot` and the Inertia configuration listener;
  - both ship the architecture rule that denies the domain layer any dependency on the facade classes.
