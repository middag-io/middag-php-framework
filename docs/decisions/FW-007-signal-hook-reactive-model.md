---
title: 'Events on symfony/event-dispatcher, hooks with WordPress grammar, and a host event bridge'
status: accepted
date: 2026-03-29
last-updated: 2026-12-28
lang: en
domains: [framework, events, kernel]
deciders: [leadership]
decision: 'Typed events run on the Symfony event dispatcher, wired by one registrar that works on any ContainerBuilder; string hooks stay in a per-instance HookManager with WordPress grammar; the host event bridge stays a contract the adapters implement; Kernel::dispatch() has the Symfony signature and fails loudly; Messenger and Worker events are not domain signals.'
related: [FW-001, FW-008, FW-011, FW-012, FW-013, FW-015, FW-016, FW-022, FW-025]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/events-hooks-host-bridge.md]
---

# FW-007: Events on symfony/event-dispatcher, hooks with WordPress grammar, and a host event bridge

## Context

Extensions react to things that already happened in three different ways. They are different tools, and a component needs to know which one to use.

| Need | Shape | Tool |
|---|---|---|
| A typed event that domain code publishes and other code subscribes to | an object, any class | the Symfony event dispatcher |
| A casual extension point that a third party can use by name, or a value that listeners transform | a string tag, positional arguments | `HookManager` |
| A broadcast that code outside the framework can hear | a dot-separated name, positional payload | `HostEventBridgeInterface` |

Four problems exist today:

- **No dispatcher.** `#[AsEventListener]` and `EventSubscriberInterface` compile to nothing, because no `event_dispatcher` service and no `RegisterListenersPass` exist in the framework's container. `MessageBusFactory` builds `SendMessageMiddleware` without a dispatcher, and the framework's own `CommandWorker` has none, so no Messenger or worker event can fire.
- **A contract with no implementation.** A bus-level signal contract with the shape of the PSR-14 dispatcher and no implementation competed with the Symfony and PSR-14 names that the same container exposes.
- **Hosts build their own container.** The Moodle adapter takes its builder from the plugin through `setBuilder()`, and the Moodle boilerplate builds a `ContainerBuilder` by hand. Wiring the dispatcher only inside the framework's own `ContainerFactory` would leave the main plugin without it. A second dispatcher registered by a downstream package would receive the autoconfigured listeners in one instance and the publishers would use the other, with no error.
- **`Kernel::dispatch()` in the adapters.** It resolves a service nobody registers, wraps every exception in a `RuntimeException` and has no `$eventName` argument.

The Symfony line supported is 7.4 to 8.x. The wiring lives in `FrameworkBundle` in 7.4. In 8.1 it moved to the `ServicesBundle` of `symfony/dependency-injection`, and the registration of kernel event aliases stayed in `FrameworkBundle`.

## Decision

### Typed events: the Symfony event dispatcher

`symfony/event-dispatcher` (`^7.4 || ^8.1`) becomes a requirement of the framework. The framework has no event dispatcher of its own, only a view of Symfony's with a limit (amendment of 2026-12-28, below).

**Registrar.** `Middag\Framework\Kernel\Container\EventDispatcherRegistrar` is `@api` and `final`:

```php
final class EventDispatcherRegistrar
{
    public static function register(ContainerBuilder $container): void;
    public static function resolve(ContainerInterface $container): EventDispatcherInterface; // Symfony\Contracts
}
```

`register()` applies to any `ContainerBuilder`. `KernelPasses::register()` (FW-022) calls it, so the framework's `ContainerFactory` and every host that builds its own builder (the Moodle `setBuilder()` path, the Moodle boilerplate, a WordPress plugin) get the dispatcher through that one call, last before the compile and after discovery, `config/services.php` and the modules (FW-012). The registrar stays `@api` and idempotent, for a builder that has no framework kernel and needs only the dispatcher; calling it before or after `KernelPasses::register()` changes nothing. It does exactly what the `ServicesBundle` of Symfony 8.1 does:

- registers the service `event_dispatcher` as `Symfony\Component\EventDispatcher\EventDispatcher`, with the tags `container.hot_path` and `event_dispatcher.dispatcher` (attribute `name: event_dispatcher`);
- adds three aliases to it: `Symfony\Component\EventDispatcher\EventDispatcherInterface`, `Symfony\Contracts\EventDispatcher\EventDispatcherInterface` and `Psr\EventDispatcher\EventDispatcherInterface`;
- adds `RegisterListenersPass` with `PassConfig::TYPE_BEFORE_REMOVING`, the type both `FrameworkBundle` 7.4 and `ServicesBundle` 8.1 use. It runs after the optimization passes and before unused services are removed, so a listener that nothing else injects stays alive. `GuaranteesPass` of FW-025 (`TYPE_BEFORE_REMOVING`, priority -100) runs after it and inspects the resulting `addListener` calls;
- autoconfigures `EventSubscriberInterface` with the tag `kernel.event_subscriber`, `EventDispatcherInterface` with `event_dispatcher.dispatcher`, and the attribute `#[AsEventListener]` with the tag `kernel.event_listener`. The attribute callback is Symfony's: on a method it sets `method` from the method, and it throws `LogicException` when the attribute on a method also declares `method`;
- adds `AddBehaviorDescribingTagsPass` for the tags `kernel.event_subscriber` and `kernel.event_listener` in `TYPE_BEFORE_OPTIMIZATION` with priority 200, only when the class exists (it does not exist in 7.4).

The registrar adds three things that the `ServicesBundle` does not do, and the `FrameworkBundle` does:

- **Event aliases.** It adds `AddEventAliasesPass` in `TYPE_BEFORE_OPTIMIZATION` at the default priority 0, as `FrameworkBundle` 8.1 does (`FrameworkBundle.php:153`); on 7.4, `FrameworkBundle` writes the same `event_dispatcher.event_aliases` parameter in `Resources/config/services.php:64`, which is the parameter the pass writes (7.4 `AddEventAliasesPass.php:33`), and `RegisterListenersPass` (`TYPE_BEFORE_REMOVING`) reads its parameter. `ReservedListenerPriorityPass` (FW-001) runs after it. The pass takes `KernelEvents::ALIASES` (and `ConsoleEvents::ALIASES` when `symfony/console` is installed), so that a listener typed on `ControllerEvent` is registered on `kernel.controller`. The framework kernel and its listeners (FW-001, FW-012) need this. It passes only the first constructor argument, which both lines accept. It does not call `RegisterListenersPass::setHotPathEvents()` or `setNoPreloadEvents()`: 8.1 deprecates them, and 7.4 has no parameter that replaces them.
- **Visibility.** Services are private by default (FW-022), and Symfony's `event_dispatcher` is public. The registrar registers it private and tags it `middag.host_entry`, so the visibility pass of FW-022 makes it public, and `Kernel::dispatch()` can read it by id.
- **A guard against a second dispatcher.** The registrar sets the container parameter `middag.event_dispatcher.registered`. A second call on the same builder does nothing. If `event_dispatcher` (or one of the three aliases) is already defined and the parameter is not set, `register()` throws a `LogicException` that says to remove the other definition and call the registrar. A component never ends up with two dispatchers.

**Resolution.** `resolve(ContainerInterface $container)` returns `event_dispatcher`. When the container has no such service, it throws `MiddagLifecycleViolationException` with a message that names `EventDispatcherRegistrar::register()` and the builder that must call it. It is the only place where this message is written. Adapters call it from `Kernel::dispatch()`.

**Semantics.** They are Symfony's, and they are the reference for typed events:

- the event name defaults to the event class (`$eventName ??= $event::class`);
- a higher priority runs first, and the default is 0;
- an event that implements `StoppableEventInterface` stops the propagation (PSR-14);
- `dispatch()` returns the same object that was passed;
- a listener exception propagates to the publisher.

**A chain has a limit (amendment of 2026-12-28).** Two events that call each other ran until the process died. An event dispatched inside 16 others, one inside another, is no longer delivered:

- nothing is thrown. `dispatch()` returns the event as if nobody listened, the events around it finish, and one warning for the whole chain goes to the log. An error would undo the work of the 16 that ran, and a chain that is only deep would lose everything;
- the limit is in `Kernel\Container\LimitedEventDispatcher` (`@internal`), a view of `event_dispatcher` with the same listeners. The three aliases point to it, `resolve()` returns it, and the Model slot receives it. `event_dispatcher` stays Symfony's class, because the kernel and the bus dispatch through it and a host checks its class;
- `HookManager` has the same limit for hooks: `doAction()` returns without running, and `applyFilters()` returns the value as it came. `HookManagerInterface` promises no limit, so an implementation over the hooks of a host may have none.

**No bridge in the OSS.** The framework does not forward an object event to a hook or to the host bridge, and the other way round. Governed delivery (outbox, reentrance protection, bridging between the three tools) is a downstream concern and consumes the `event_dispatcher` service. A downstream package never registers its own dispatcher.

**Dumped container.** The dispatcher and the listener wiring behave the same on the compiled builder and on the dumped container (FW-022).

### No `SignalDispatcherInterface` in the OSS

The OSS has no `SignalDispatcherInterface`. It speaks `Symfony\Contracts\EventDispatcher\EventDispatcherInterface` and the PSR-14 interface only. A package that wants its own governed contract defines it with its own name in its own namespace. The comments in `HostEventBridgeInterface`, `MessageBusInterface`, and `ServiceMap`, and in the standalone runtime, that mention signals are rewritten.

### Hooks: `HookManager`

`HookManager` and `HookManagerInterface` stay, with WordPress grammar. This is a deliberate difference from the Symfony dispatcher, and the documentation says so:

| | `HookManager` (WordPress grammar) | Symfony event dispatcher |
|---|---|---|
| Priority order | lower runs first | higher runs first |
| Default priority | 10 | 0 |
| Same priority | registration order | registration order |
| Stop the chain | not possible: every callback runs | `stopPropagation()` on a `StoppableEventInterface` |
| Same callable registered twice | runs twice (WordPress deduplicates identical callables; `HookManager` does not) | runs twice |
| Filters | `applyFilters()` threads a value through the callbacks | no value threading |
| Callback arguments | positional, `$args` limits how many are passed | one event object |
| State | per instance, never static | per dispatcher service |
| Callback exceptions | propagate, never swallowed | propagate |

- A hook tag is a free string. The page documents a naming convention (`vendor.component.thing`); nothing validates it.
- `Middag\Framework\Kernel\Facade\HookFacade` is a facade over `HookManagerInterface` (FW-022 describes facades and slots). It is not `final`, so a plugin can put it in its own slot, and its `getFacadeAccessor()` returns `HookManagerInterface::class`. `HookManagerInterface` is the accessor service, registered by `FrameworkDefaults` (FW-022) as `HookManager` for every host, only when the id is not already bound, so a host or plugin binding wins and an adapter inherits it without a binding of its own. The state lives on the resolved service.
- **A filter that returns nothing is told to who develops (amendment of 2026-12-28).** With `kernel.debug` on, a callback that receives a value and returns null gives one warning, with its name or, for a closure, its file and line. The null goes on to the next one, as in WordPress: leaving it out would surprise who writes for that grammar. `HookManager` cannot tell a forgotten `return` from a null returned on purpose, so it is only a warning, and production says nothing.
- `HookManager` does not use the event dispatcher, and the event dispatcher does not use `HookManager`.

### Host event bridge

`HostEventBridgeInterface` stays an `@api` contract with no implementation in the framework. The adapters implement it.

- Its docblock states the contrast with Symfony and PSR-14: a name instead of an event object, positional payload, void listeners, no `stopPropagation()`, lower priority first, default priority 10, and no deduplication of identical callables (WordPress deduplicates them; `HostEventBridgeInterface` implementations over native WordPress hooks inherit that).
- **Moodle.** `MoodleHostEventBridge` delegates to `HookManagerInterface`. It is in memory and in process: only listeners registered through the MIDDAG bridge hear a dispatch. Native Moodle code does not hear it. To reach native code, Moodle offers two mechanisms, and an adapter adopts one of them as a separate item with no change in the framework:
  - the Hooks API (Moodle 4.3 and later): a typed hook class and callbacks declared in `db/hooks.php`. Moodle's `\core\hook\manager` implements the PSR-14 dispatcher;
  - the Events API: `\core\event\base::trigger()` with observers declared in `db/events.php`.
- The PSR-14 alias of the MIDDAG container points to the component's Symfony dispatcher. It never points to `\core\hook\manager`.
- **WordPress.** The WordPress adapter implements the contract over the native action API, so native code hears the broadcast.

### `HostKernelInterface::dispatch()`

```php
public static function dispatch(object $event, ?string $eventName = null): object;
```

- The signature is the one of `Symfony\Contracts\EventDispatcher\EventDispatcherInterface::dispatch()`.
- An adapter implements it as `EventDispatcherRegistrar::resolve(static::container())->dispatch($event, $eventName)`, called on the plugin's own kernel class, so the container is the plugin's (FW-016, kernel slot).
- It does not wrap exceptions. A listener exception reaches the caller with its own type and trace. There is no `try/catch` and no `RuntimeException`.
- When the dispatcher is missing, the failure is the loud one of `resolve()`, and the message names the registrar.
- The static entry point is a bounded exception to FW-016: host callbacks (a Moodle `lib.php` function, a WordPress hook callback) cannot receive an injected dispatcher.

### Messenger and Worker events are not domain signals

`SendMessageMiddleware` and the Symfony `Worker` that FW-008 runs receive the `event_dispatcher` service by reference (`service('event_dispatcher')` in their definitions), and dispatch infrastructure events through it:

- from `Worker`: `WorkerStartedEvent`, `WorkerRunningEvent`, `WorkerMessageReceivedEvent`, `WorkerMessageHandledEvent`, `WorkerMessageFailedEvent`, `WorkerRateLimitedEvent`, `WorkerStoppedEvent`;
- from `SendMessageMiddleware`: `SendMessageToTransportsEvent`, `MessageSentToTransportsEvent`.

They describe how messages move, not what happened in the domain. Rules:

- the framework defines no domain event with these names, and no domain rule listens to them;
- they are for operations: stopping an idle worker, logging, metrics;
- the page "Events × hooks × host bridge" lists them apart from domain events.

### Documentation

The page "Events × hooks × host bridge" in the framework reference carries the table of the Context section, the priority table above, the Moodle statement and the Messenger rule. The README links to it.

## Symfony/Laravel reference

Versions checked: `symfony/event-dispatcher` v7.4.17 and v8.1.5, `symfony/event-dispatcher-contracts` v3.8.1, `symfony/framework-bundle` v7.4.24 and v8.1.12, `symfony/dependency-injection` v7.4.25 and v8.1.13, `symfony/messenger` v7.4.24 and v8.1.12, `laravel/framework` v13.45.0. Every line below was opened in both trees.

| Behaviour | Reference |
|---|---|
| Service `event_dispatcher`, tags, three aliases | 7.4 `framework-bundle/Resources/config/services.php` `:80-86`; 8.1 `dependency-injection/Kernel/Resources/config/services.php` `:51-57` |
| The service is public in Symfony | 7.4 `services.php` `:81`; 8.1 `:52` (the framework makes it public through the host-entry tag instead) |
| `RegisterListenersPass` in `TYPE_BEFORE_REMOVING` | 7.4 `framework-bundle/FrameworkBundle.php` `:143`, `:169`; 8.1 `dependency-injection/Kernel/ServicesBundle.php` `:53-55` |
| Pass type constant | `dependency-injection/Compiler/PassConfig.php` 7.4 and 8.1 `:28` |
| Autoconfiguration of `EventSubscriberInterface` and `EventDispatcherInterface` | 7.4 `framework-bundle/DependencyInjection/FrameworkExtension.php` `:772-775`; 8.1 `ServicesBundle.php` `:82-89` |
| Autoconfiguration of `#[AsEventListener]`, `LogicException` for a method with `method` | 7.4 `FrameworkExtension.php` `:821-831`; 8.1 `ServicesBundle.php` `:102-111` |
| `AddBehaviorDescribingTagsPass` for the event tags | 8.1 `ServicesBundle.php` `:57-64`; the class does not exist in 7.4 (`dependency-injection/Compiler/`) |
| Kernel event aliases | 7.4 `framework-bundle/Resources/config/services.php` `:63-69` (parameter set directly; `AddEventAliasesPass` exists in 7.4 but `FrameworkBundle` does not use it); 8.1 `framework-bundle/FrameworkBundle.php` `:153-166` (`AddEventAliasesPass`); `http-kernel/KernelEvents.php` `ALIASES` 7.4 and 8.1 `:118` |
| `AddEventAliasesPass` constructor | 7.4 `event-dispatcher/DependencyInjection/AddEventAliasesPass.php` `:23-37` (one argument); 8.1 `:23-54` (constructor `:30-34`: aliases, hot-path events, no-preload events; `process()` writes the three parameters) |
| Hot-path and no-preload setters deprecated | 7.4 `RegisterListenersPass.php` `:34-46` (not deprecated); 8.1 `:36-57` (`trigger_deprecation` at `:38` and `:52`) |
| `RegisterListenersPass` reads tags, priority default 0, `addListener` calls | 7.4 `RegisterListenersPass.php` `:65`, `:88`, `:111`, `:127`; 8.1 `:84`, `:107`, `:130`, `:146` |
| `#[AsEventListener]` priority default 0 | `event-dispatcher/Attribute/AsEventListener.php` 7.4 and 8.1 `:31` |
| `dispatch(object $event, ?string $eventName = null): object`, name defaults to the class | `event-dispatcher-contracts/EventDispatcherInterface.php` v3.8.1 `:32`; `event-dispatcher/EventDispatcher.php` 7.4 and 8.1 `:45-60` (`:47`) |
| Stoppable events, same object returned | `EventDispatcher.php` 7.4 and 8.1 `:198-208` (`:200-205`), `:59` |
| Higher priority first (`krsort`) | `EventDispatcher.php` 7.4 and 8.1 `:216` |
| Worker events | 7.4 `messenger/Worker.php` `:96`, `:133`, `:153`, `:172`, `:180-181`, `:282`, `:299`, `:336`; 8.1 `:108` (the started event also carries the end time and the sleep option), `:157`, `:183`, `:202`, `:210-211`, `:292`, `:309`, `:346` |
| `SendMessageMiddleware` events, nullable dispatcher | 7.4 `messenger/Middleware/SendMessageMiddleware.php` `:32-37`, `:55`, `:66`; 8.1 `:33-38`, `:58`, `:69` |
| Laravel `dispatch($event, $payload = [], $halt = false)` (not adopted) | `illuminate/events` v13.45.0 `Dispatcher.php` `:281` |
| Moodle Hooks API and Events API (checked on a Moodle 5.0 tree) | `lib/classes/hook/manager.php` `:45-47`, `:281` (`final class manager implements EventDispatcherInterface, ListenerProviderInterface`); `lib/classes/event/base.php` `:775` (`final public function trigger()`) |

Where 7.4 and 8.1 differ, and what the registrar does:

- The wiring moved from `FrameworkBundle` to the `ServicesBundle`. The registrar writes the 8.1 wiring by hand, which also works on 7.4.
- `AddBehaviorDescribingTagsPass` exists only in 8.1. The registrar adds it when the class exists.
- `setHotPathEvents()` and `setNoPreloadEvents()` are deprecated in 8.1. The registrar does not call them.
- `AddEventAliasesPass` takes one argument in 7.4 and three in 8.1. The registrar passes one.
- In 8.1 the autoconfiguration of `EventSubscriberInterface` is no longer in `FrameworkExtension`. The registrar registers it itself in both lines.

## Deliberate exceptions

- **`HookManager` has WordPress grammar.** Priority 10 as default, the lower number first and no `stopPropagation()` are the opposite of Symfony. Adopting Symfony's order would break every WordPress extension author. Filters have no Symfony equivalent. `HookManager` is not built on top of the dispatcher, because inverting the priority and fitting filters on void listeners gives a fragile layer.
- **`HostEventBridgeInterface` keeps names, positional payload and void listeners.** WordPress native code does not hear the Symfony dispatcher, and the Moodle native mechanisms are typed. The contract is the common denominator of the two hosts. It is an `@api` contract with an own name (`HostEvent`, not `Dispatcher`) so nobody mistakes it for PSR-14.
- **The Moodle bridge is in memory only.** Moodle has no generic broadcast by string name with a positional payload. The bridge serves MIDDAG listeners. Native code is reached by the Hooks API or the Events API.
- **`event_dispatcher` is registered private and tagged as a host entry.** Symfony registers it public. The framework keeps one place that calls `setPublic(true)` (FW-022).
- **The registrar sets kernel event aliases.** The `ServicesBundle` does not; the `FrameworkBundle` does. The framework kernel dispatches `kernel.*` events, so the aliases belong with the dispatcher.
- **No hot-path or no-preload tuning.** Both setters are deprecated in 8.1 and do not exist in a replacing form in 7.4. The framework does not preload.
- **The registrar throws on an existing `event_dispatcher`.** Symfony's bundles overwrite silently. Here a second dispatcher is the failure the registrar prevents.
- **`Kernel::dispatch()` is static.** FW-016 covers it: host entry points cannot receive injection. Laravel's `dispatch($event, $payload, $halt)` is not adopted: `Kernel::dispatch()` has the Symfony signature, because the behaviour is Symfony's.
- **`resolve()` throws `MiddagLifecycleViolationException`.** The typed hierarchy of FW-010 applies to framework failures. The message is the loud part.
- **No OSS bridge between events and hooks.** Bridging needs rules about order, reentrance and delivery that are governed infrastructure (FW-011).

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| Registrar: service, tags, three aliases, `RegisterListenersPass` type, autoconfiguration, on a bare `ContainerBuilder` | `tests/Kernel/Container/EventDispatcherRegistrarTest` (`theThreeAliasesResolveTheSameDispatcher`) | coded |
| A chain of events, or of hooks, stops at 16 with one warning, and what already ran finishes (amendment of 2026-12-28) | `tests/Kernel/Container/LimitedEventDispatcherTest`, `tests/Kernel/Manager/HookManagerRemovalTest` (`testTwoHooksThatCallEachOtherStopAtSixteenWithOneWarning`, `testAFilterPastTheLimitReturnsTheValueAsItCame`) | coded |
| `#[AsEventListener]` and a subscriber receive an event dispatched through the compiled container | `tests/Kernel/Container/EventDispatcherRegistrarTest` (`anAsEventListenerAndASubscriberReceiveTheEventInPriorityOrder`) | coded |
| A listener typed on `ControllerEvent` is registered on `kernel.controller` | `tests/Kernel/Container/EventDispatcherRegistrarTest` (`aListenerTypedOnAKernelEventClassIsRegisteredOnItsAlias`) | coded |
| The registrar is idempotent and refuses a second dispatcher | `tests/Kernel/Container/EventDispatcherRegistrarTest` (`aSecondRegistrationOnTheSameBuilderDoesNothing`, `anotherDispatcherIsRefused`) | coded |
| The dispatcher is public through the host-entry tag and nothing else | `tests/Kernel/Container/EventDispatcherRegistrarTest` (`theDispatcherIsPublicThroughTheHostEntryTagAndNothingElse`) | coded |
| Same behaviour on the dumped container | `tests/Kernel/CachedContainerParityTest` (`theEventDispatcherAndItsListenersHoldOnTheDumpedContainer`) | coded |
| No deprecation on 8.1 and a working registrar on 7.4 | `tests/Kernel/Container/EventDispatcherRegistrarTest` and `tests/Kernel/Event/KernelDispatchTest`, run with `failOnDeprecation="true"` (`phpunit.xml`) by the CI matrix jobs on Symfony 7.4 (`check (PHP 8.3)`), 8.1 (`check (PHP 8.4, highest, Symfony 8.1)`) and the highest line | coded |
| `Kernel::dispatch()` contract: name defaults to the class, the same object is returned, `$eventName` is honoured, a stoppable event stops | `tests/Kernel/Event/KernelDispatchTest` (`dispatchReturnsTheSameEventObject`, `anExplicitEventNameIsHonoured`, `aStoppedEventSkipsTheLowerPriorityListeners`) | coded |
| `resolve()` fails loudly and names the registrar | `tests/Kernel/Event/KernelDispatchTest` (`withoutTheRegistrarDispatchFailsNamingIt`) | coded |
| A listener exception reaches the caller unchanged | `tests/Kernel/Event/KernelDispatchTest` (`aListenerExceptionReachesTheCallerUnwrapped`) | coded |
| `SignalDispatcherInterface` does not exist | `tests/Kernel/Event/SignalDispatcherAbsentTest` | coded |
| Messenger and Worker events go through the shared dispatcher | `tests/Bus/MessengerEventsSharedDispatcherTest` | coded |
| The framework implements no `HostEventBridgeInterface` | `tests/Kernel/Event/HostEventBridgeContractTest` | coded |
| Lower priority first, default 10, registration order inside a priority, every callback runs | `tests/Kernel/Manager/HookManagerGrammarTest` | coded |
| Lower priority first for filters | `tests/Kernel/Manager/HookManagerTest` (`testApplyFiltersRunsLowerPriorityFirst`) | coded |
| With debug on, a filter that returns nothing gives one warning with its name, and the value goes on as before (amendment of 2026-12-28) | `tests/Kernel/Manager/HookManagerForgottenReturnTest` | coded |
| Per-instance hook registry | `tests/Kernel/Manager/HookManagerTest` (`testInstancesDoNotShareState`) | coded |
| Callback exceptions are not swallowed | `tests/Kernel/Manager/HookManagerTest` (`testDoActionDoesNotSwallowCallbackExceptions`, `testApplyFiltersDoesNotSwallowCallbackExceptions`) | coded |
| Remove by identity, introspection (`didAction`, `currentFilter`, `doingAction`) | `tests/Kernel/Manager/HookManagerRemovalTest` | coded |

## Consumer impact

- **middag-io/moodle:**
  - the `setBuilder()` closure path calls `KernelPasses::register()` (FW-022) on the builder it receives, which registers the dispatcher;
  - `Kernel::dispatch()` takes `?string $eventName = null`, calls `EventDispatcherRegistrar::resolve()` and drops the `try/catch` that wrapped exceptions;
  - `MoodleHostEventBridge` documents that it is in memory only and points to the Hooks API and the Events API;
  - imports of `SignalDispatcherInterface` go away.
- **middag-io/wordpress:**
  - the plugin's builder calls `KernelPasses::register()`, or uses the framework's `ContainerFactory`, which calls it; either way the dispatcher is registered;
  - `Kernel::dispatch()` changes the same way;
  - `WpHostEventBridge` documents the contrast with Symfony and PSR-14;
  - the hook facade of each plugin follows FW-022.
- **Demo:**
  - `domain/` publishes typed events and listens with `#[AsEventListener]`; side effects use events plus asynchronous commands;
  - a test proves that a listener receives an event sent by `Kernel::dispatch()` in each target;
  - nothing in `domain/` listens to Messenger or Worker events.
- **Boilerplates:**
  - the Moodle boilerplate calls `KernelPasses::register()` on the builder it creates by hand, and ships a test that a `#[AsEventListener]` receives an event from `Kernel::dispatch()`;
  - the WordPress boilerplate shows the three tools with one example each, and links to the page.
- **Downstream packages** that register their own `event_dispatcher` remove that registration and call the registrar, or the registrar throws at build time.
