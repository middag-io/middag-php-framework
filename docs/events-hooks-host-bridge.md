# Events × hooks × host bridge

The framework gives extensions three ways to react to something that already happened. They are different tools: pick by the shape of what you publish.

| Need | Shape | Tool |
|---|---|---|
| A typed event that domain code publishes and other code subscribes to | an object, any class | Symfony's event dispatcher |
| A casual extension point that a third party uses by name, or a value that listeners transform | a string tag, positional arguments | `HookManager` (filters and actions) |
| A broadcast that code outside the framework can hear | a dot-separated name, positional payload | `HostEventBridgeInterface` |

## Typed events: Symfony's event dispatcher

The framework has no dispatcher of its own. `Middag\Framework\Kernel\Container\EventDispatcherRegistrar::register()` wires `symfony/event-dispatcher` on any `ContainerBuilder`, as Symfony's own bundles do:

- the `event_dispatcher` service, with three aliases: `Symfony\Component\EventDispatcher\EventDispatcherInterface`, `Symfony\Contracts\EventDispatcher\EventDispatcherInterface` and `Psr\EventDispatcher\EventDispatcherInterface`;
- `RegisterListenersPass` and the autoconfiguration of `#[AsEventListener]` and `EventSubscriberInterface`;
- the kernel event aliases, so a listener typed on `ControllerEvent` listens to `kernel.controller`.

`KernelPasses::register()` calls the registrar, so you never call it yourself:

- `ContainerFactory::build()` makes that call;
- a host that builds its own builder (the Moodle `setBuilder()` path, a hand-built boilerplate) makes it once, before the compile.

Registering a second dispatcher fails, so publishers and listeners always share the same listeners.

### Events that call each other

A listener may dispatch another event. When two events call each other, the chain stops at 16 events, one inside another. The next one is not delivered: `dispatch()` returns the event as if nobody listened, the 16 around it finish, and one warning in the log names the chain. Nothing is thrown, so what the listeners saved stays saved. Hooks have the same limit: `doAction()` returns, and `applyFilters()` returns the value as it came.

The limit holds for whoever injects the dispatcher by one of the three interfaces, for `HostKernelInterface::dispatch()` and for the events of the models. The service `event_dispatcher` itself, which the kernel and the bus use, is Symfony's, with no limit.

```php
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final class SendWelcomeMail
{
    #[AsEventListener]
    public function __invoke(UserRegistered $event): void
    {
        // ...
    }
}

// Publish: inject Symfony\Contracts\EventDispatcher\EventDispatcherInterface.
$dispatcher->dispatch(new UserRegistered($userId));
```

A host kernel's `HostKernelInterface::dispatch(object $event, ?string $eventName = null): object` has the signature of Symfony's `dispatch()`. It delegates to `EventDispatcherRegistrar::resolve($container)`. If the dispatcher is missing, it fails with a message that names the registrar. A listener exception reaches the caller unwrapped.

### Messenger and worker events are not domain events

Symfony's `Worker` and `SendMessageMiddleware` dispatch infrastructure events through the same dispatcher:

- from the `Worker`: `WorkerStartedEvent`, `WorkerRunningEvent`, `WorkerMessageReceivedEvent`, `WorkerMessageHandledEvent`, `WorkerMessageFailedEvent`, `WorkerRateLimitedEvent` and `WorkerStoppedEvent`;
- from `SendMessageMiddleware`: `SendMessageToTransportsEvent` and `MessageSentToTransportsEvent`.

These events describe how messages move, not what happened in the domain. Use them for operations, such as stopping an idle worker, logs or metrics. Never put a domain rule on them.

## Hooks: `HookManager`

`HookManagerInterface` (default implementation `HookManager`, static proxy `HookFacade`) keeps WordPress's grammar on purpose. Adopting Symfony's order would break every WordPress extension author, and filters have no Symfony equivalent.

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

- A hook tag is a free string. Use the `vendor.component.thing` convention. Nothing validates it.
- `HookManager` does not use the event dispatcher, and the event dispatcher does not use `HookManager`.
- A filter is not an event. When listeners transform a value, use a filter. When they only react to an object, use an event.

## Host event bridge

`HostEventBridgeInterface` is a contract for adapters. The framework ships no implementation of it. It differs from Symfony's dispatcher and from PSR-14 in these ways:

- it takes a name instead of an event object;
- the payload is positional;
- listeners return nothing;
- there is no `stopPropagation()`;
- a lower priority runs first, and the default is 10;
- an identical callable is not deduplicated. An implementation over native WordPress hooks inherits WordPress's deduplication.

On each host:

- **Moodle.** `MoodleHostEventBridge` delegates to `HookManagerInterface`. It runs in memory and in process, so only listeners registered through the bridge hear a dispatch, and native Moodle code does not. To reach native code, an adapter uses one of these:
  - the Moodle Hooks API (4.3 and later): a typed hook class and callbacks in `db/hooks.php`;
  - the Events API: `\core\event\base::trigger()` with observers in `db/events.php`.

  The PSR-14 alias of the framework container always points to the plugin's Symfony dispatcher, never to `\core\hook\manager`.
- **WordPress.** The adapter implements the bridge over the native action API, so native code hears the broadcast.

## Decision record

[FW-007: Events on symfony/event-dispatcher, hooks with WordPress grammar, and a host event bridge](decisions/FW-007-signal-hook-reactive-model.md).
