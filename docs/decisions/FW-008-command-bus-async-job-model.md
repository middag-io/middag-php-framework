---
title: 'Messenger and scheduler: one bus, the Symfony worker, routing by attribute, recurring commands'
status: accepted
date: 2026-03-29
last-updated: 2026-12-29
lang: en
domains: [framework, bus]
deciders: [leadership]
decision: 'One Symfony Messenger bus assembled by definitions that mirror FrameworkBundle, handlers by #[AsMessageHandler], routing by #[AsMessage(transport:)], the Symfony Worker built by a framework factory with the official listeners plus one idle-stop listener, a serializer that keeps the payload contract, host tasks that never rethrow except when the retry or failure send fails or the plugin cannot boot, and symfony/scheduler driven by #[RecurringCommand].'
related: [FW-007, FW-012, FW-015, FW-016, FW-017, FW-022, FW-023, FW-024, FW-025]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/command-bus.md]
---

# FW-008: Messenger and scheduler: one bus, the Symfony worker, routing by attribute, recurring commands

## Context

Business work needs a unit that can be tested and triggered outside a scheduler, and that runs either inline or later on a worker. An application that runs standalone has no Moodle or WordPress cron and no proprietary package, so it still needs a durable queue, retry and recurring triggers. A plugin that runs inside Moodle or WordPress has the host's own task system, which already retries failed tasks.

`symfony/messenger` and `symfony/scheduler` ship every piece of that: handler discovery, the bus, routing, the `Worker`, retry, the failure transport, the Doctrine transport and a scheduler. What they do not ship outside FrameworkBundle is the wiring. The framework builds a plain `ContainerBuilder` (FW-022), so it carries the service definitions that FrameworkBundle adds, and it chooses how a host drives a `Worker`.

Facts that shape the design:

- `MessengerPass` needs more than the handler tag. `registerBusMiddleware()` looks up `messenger.middleware.<id>` for every middleware and throws `Invalid middleware: service "<id>" not found` without it. The senders locator, the receiver locator, the failure transport and the retry strategy locator are filled by the FrameworkBundle extension, not by the pass.
- A `Worker` stops for good after `stop()`: `shouldStop` is set by `stop()` and never reset. A host that runs one tick at a time builds a new `Worker` per tick.
- The `Worker` has no stop on an empty queue. It emits `WorkerRunningEvent` with `isWorkerIdle() === true` before it sleeps, and stops when a listener has called `stop()`. The time limit is the `time_limit` option of `Worker::run()`, which exists since symfony/messenger 7.4.10 (the floor of `composer.json`) and is how Symfony's own `ConsumeMessagesCommand` stops on time on 7.4 and 8.x. The framework never instantiates `StopWorkerOnTimeLimitListener`.
- A queue row is data an attacker may reach. PHP `unserialize()` on it, or instantiating a class named by the row, is the gadget path. The payload contract (`toPayload()`/`fromPayload()`) and a closed list of stamps keep that path shut (Serialized-payload contract).
- A host task system retries on its own. A task that rethrows after Messenger already scheduled a retry runs the message twice.
- 7.4 and 8.1 differ in the wiring: 8.1 adds `DecodeFailedMessageMiddleware`, `HandleMessageMiddleware` takes a clock, `Serializer::decode()` and `DoctrineReceiver` return an envelope that wraps a decode failure instead of throwing, the services resetter moved to the DependencyInjection component, and `RecoverableMessageHandlingException` gained `forceRetry`. Each difference is stated where it matters.

## Decision

### Handlers

- `#[AsMessageHandler]` (`handles`, `method`, `priority`, `fromTransport`, `bus`) is the only way to declare a handler. The framework has no handler attribute, no convention locator and no explicit-map locator of its own.
- `Middag\Framework\Bus\DependencyInjection\MessengerAutoconfiguration::register(ContainerBuilder $container)` adds the autoconfiguration FrameworkBundle adds. `MessengerDefinitions::register()` calls it, so one call to the definitions gives a container the service definitions and the markers below, and `#[AsMessageHandler]` always produces its tag:

  | Marker | Effect |
  |---|---|
  | `#[AsMessageHandler]` on a class or method | tag `messenger.message_handler`, `fromTransport` becomes `from_transport`, a method-level attribute that also sets `method` throws `LogicException` |
  | `BatchHandlerInterface` | tag `messenger.message_handler` |
  | `MessengerTransportFactoryInterface` | tag `messenger.transport_factory` |
  | `#[AsMessage]` on a class | tags `container.excluded` and `messenger.message` with `transports` (the attribute's transport list) and, when the installed `AsMessage` has it (8.1), `serializedTypeName`: a message is not a service. The framework registers this configurator itself on both lines, because 7.4 FrameworkBundle only tags `container.excluded`, and `MessageRoutingPass` reads the `messenger.message` tag. `CommandSerializer` writes the class name as `type`, so `serializedTypeName` is ignored |
  | `CommandInterface` | tag `container.excluded`: a command is not a service |
  | `#[AsSchedule]` | tag `scheduler.schedule_provider` with `name` |
  | `#[AsCronTask]`, `#[AsPeriodicTask]` | tag `scheduler.task` with the attribute properties and `trigger` (`cron` or `every`) |
  | `#[RecurringCommand]` | resource tag `middag.recurring_command` |

- A sync-only message class that carries none of these markers is kept out of the services the Symfony way: `#[Exclude]` or the discovery `exclude` glob (FW-022).
- `KernelPasses::register()` (FW-022) is the one owner of the passes of this record. It adds `AddScheduleMessengerPass` and `MessengerPass` in `PassConfig::TYPE_BEFORE_OPTIMIZATION` at priority 0, `AddScheduleMessengerPass` first as FrameworkBundle does, because it registers the schedule receivers that `MessengerPass` reads, and it adds `MessageRoutingPass` and `RecurringCommandPass` (`TYPE_BEFORE_OPTIMIZATION`, priority 10, below) before both. `MessengerPass` does nothing for a container with no `messenger.bus` tag and no `messenger.receiver_locator` (`MessengerPass::process()`), so adding it for every container is harmless. The two priority-10 passes do not depend on each other and both run below Symfony's autoconfiguration at 100, so they see the `messenger.message` tags it adds. A pass of a module or of the component that tags messages runs at a priority from 11 to 99, so the priority-10 passes see its tags (FW-022, Component composition).
- A message with no handler fails. `HandleMessageMiddleware` is built with `allowNoHandlers = false`, so a sync dispatch throws `NoHandlerForMessageException`. An async message fails in the worker; `NoHandlerForMessageException` is not unrecoverable, so the retry strategy counts it and the message reaches the failure transport once the retries are spent. Nothing is dropped silently.
- Handlers stay private. The locator `MessengerPass` builds for each bus (`<bus>.messenger.handlers_locator`) is the only reader (FW-022).

### Definitions that mirror FrameworkBundle

Two classes in `Middag\Framework\Bus\DependencyInjection` register everything the pass needs. Service ids are FrameworkBundle's, so documentation, tooling and the console commands of FW-025 apply as they are.

`MessengerDefinitions::register(ContainerBuilder $container)` registers the fixed part of `messenger.php` and then calls `MessengerAutoconfiguration::register($container)`:

| Id | Class | Notes |
|---|---|---|
| `messenger.middleware.add_default_stamps_middleware` | `AddDefaultStampsMiddleware` | |
| `messenger.middleware.add_bus_name_stamp_middleware` | `AddBusNameStampMiddleware` | abstract: takes the bus id |
| `messenger.middleware.reject_redelivered_message_middleware` | `Middag\Framework\Bus\Middleware\RejectLostDeliveryMiddleware` (`@internal`, amendment of 2026-12-24) | extends Symfony's `RejectRedeliveredMessageMiddleware`, for `doctrine://` too; see Retry |
| `Middag\Framework\Bus\DeliveryPolicies`, `middag.bus.delivery_listener` | `DeliveryPolicies`, `Middag\Framework\Bus\Worker\DeliveryListener` (`@internal`) | own: what each type says about its delivery; see Delivery of each type |
| `Middag\Framework\Observability\RequestId`, `middag.bus.request_id_listener` | `RequestId`, `Middag\Framework\Bus\Worker\RequestIdListener` (`@internal`) | own: the id of the request goes with the message (amendment of 2026-12-28, "The id of the request"); tag `kernel.event_subscriber` |
| `messenger.middleware.dispatch_after_current_bus` | `DispatchAfterCurrentBusMiddleware` | |
| `messenger.middleware.decode_failed_message_middleware` | `DecodeFailedMessageMiddleware` | 8.1 only, with `messenger.transport.serializer_locator` |
| `messenger.middleware.failed_message_processing_middleware` | `FailedMessageProcessingMiddleware` | |
| `messenger.middleware.send_message` | `SendMessageMiddleware` | abstract: takes `allowNoSenders`; arguments `messenger.senders_locator` and `event_dispatcher` |
| `messenger.middleware.handle_message` | `HandleMessageMiddleware` | abstract: handler locator and `allowNoHandlers`; on 8.1 also the `clock` service (nullable) |
| `messenger.middleware.validation` | `ValidationMiddleware` | available, not in the default stack |
| `messenger.middleware.middag_profiling` | `ProfilingMiddleware` | own, see below |
| `messenger.middleware.middag_user_context` | `UserContextMiddleware` (`@internal`) | own: arguments a closure of `UserContextResolverInterface` (built only when a send asks it), `messenger.senders_locator` and the frame `middag.bus.user_context_frame` (`UserContextFrame`, `@internal`); see "Who stamps the user context" |
| `messenger.middleware.middag_user_context_frame` | `UserContextFrameMiddleware` (`@internal`) | own: argument the same frame; the half that opens the frame where an envelope is actually handled |
| `messenger.senders_locator` | `SendersLocator` | map and sender locator are filled by the configurator |
| `messenger.receiver_locator` | `ServiceLocator` | tag `container.service_locator`, filled by `MessengerPass` |
| `messenger.retry_strategy_locator` | `ServiceLocator` | filled by the configurator |
| `messenger.retry.abstract_multiplier_retry_strategy` | `MultiplierRetryStrategy` | abstract: `maxRetries`, `delay`, `multiplier`, `maxDelay`, `jitter` |
| `messenger.retry.send_failed_message_for_retry_listener` | `SendFailedMessageForRetryListener` | tag `kernel.event_subscriber` |
| `messenger.failure.add_error_details_stamp_listener` | `Middag\Framework\Bus\Worker\FailureDetailsListener` (amendment of 2026-12-22; was `AddErrorDetailsStampListener`) | tag `kernel.event_subscriber` |
| `messenger.listener.stop_worker_on_stop_exception_listener` | `StopWorkerOnCustomStopExceptionListener` | tag `kernel.event_subscriber` |
| `messenger.listener.reset_memory_usage` | `ResetMemoryUsageListener` | tag `kernel.event_subscriber` |
| `messenger.failure.send_failed_message_to_failure_transport_listener` | `SendFailedMessageToFailureTransportListener` | tag `kernel.event_subscriber`; registered whenever a failure transport is configured, which is always the case once a transport is not synchronous (see Routing) |
| `messenger.transport_factory` | `TransportFactory` | `tagged_iterator('messenger.transport_factory')` |
| `messenger.transport.sync.factory`, `messenger.transport.in_memory.factory` | `SyncTransportFactory`, `InMemoryTransportFactory` | tag `messenger.transport_factory` |
| `messenger.routable_message_bus` | `RoutableMessageBus` | bus locator filled by `MessengerPass` |
| `messenger.redispatch_message_handler` | `RedispatchMessageHandler` | handler of `RedispatchMessage` |
| `messenger.default_serializer` | alias of `CommandSerializer` | see Serialization |
| `scheduler.messenger.service_call_message_handler`, `scheduler.messenger_transport_factory`, `scheduler.event_listener` | the three of Symfony's `scheduler.php` | what `#[AsCronTask]` and `schedule://` need |

Not defined: the AMQP, Redis, SQS and Beanstalkd factories (a component with the bridge installs it, and the autoconfiguration above tags its factory), `PhpSerializer`, the signing serializer, the lock-based deduplication middleware and its listeners, and the `traceable` middleware.

`MessengerConfigurator::configure(ContainerBuilder $container, MessengerOptions $options)` is what `registerMessengerConfiguration()` does with the config tree, as plain code. `MessengerOptions` is a `final readonly` value object:

```php
final readonly class MessengerOptions
{
    /**
     * @param array<string, TransportOptions>                    $transports
     * @param array<class-string|'*', list<string>>              $routing      extra routes for classes that cannot carry #[AsMessage]
     * @param array<string, BusOptions>                          $buses        default: one bus, messenger.bus.default
     */
    public function __construct(
        public array $transports = [],
        public ?string $failureTransport = null,   // required as soon as one transport is not synchronous
        public array $routing = [],
        public array $buses = [],
        public ?string $defaultBus = null,
        public array $delivery = [],               // class => Delivery, for a type that the application cannot annotate
    ) {}
}
```

`TransportOptions` has `dsn`, `options`, `serializer` (service id, default `messenger.default_serializer`), `retryStrategy` (service id, or `max_retries`, `delay`, `multiplier`, `max_delay`, `jitter`) and `failureTransport`. The configurator then does what FrameworkBundle does:

- registers each bus as a `MessageBus` tagged `messenger.bus`, with the middleware list in the `<bus>.middleware` parameter that `MessengerPass` consumes; the default bus gets the alias `messenger.default_bus` and the `MessageBusInterface` alias;
- registers each transport as `messenger.transport.<name>`, built by `messenger.transport_factory`, tagged `messenger.receiver` with `alias` and `is_failure_transport`;
- registers one retry strategy per transport, `messenger.retry.multiplier_retry_strategy.<name>`, with these waits before each new attempt: 30 seconds, 2 minutes and 10 minutes, the last one repeated, each with a random part of at most one fifth, and 3 retries (`ListedWaitsRetryStrategy`, `@internal`, amendment of 2026-12-28). A transport that names `delay`, `multiplier` or `max_delay` gets a child of the abstract one, with Symfony's defaults for the rest (3 retries, 1000 ms, multiplier 2, no maximum delay, jitter 0.1). A `retryDelay` that a recoverable exception carries is the wait, as in Symfony;
- registers the senders locator (`ServiceLocatorTagPass::register()` over the transports, keyed by alias and by service id), the retry strategy locator, and the failure transports locator, and fills the listeners that take them;
- on 8.1, fills `messenger.transport.serializer_locator`; on 7.4 it does not exist.

The default middleware stack of a bus, in this order, is the one FrameworkBundle builds, with the profiling middleware first (where the `traceable` middleware sits in debug):

1. `middag_profiling`, only when a `ProfileCollectorInterface` is bound at compile time: `ProfilingMiddlewarePass` (`@internal`, before `MessengerPass`) adds it, wherever the collector was bound (a project's services file, a module's `build()`), and removes the middleware definition when none is bound, so a container without a collector compiles
2. `add_default_stamps_middleware`
3. `add_bus_name_stamp_middleware` (argument: the bus id)
4. `reject_redelivered_message_middleware`
5. `middag_user_context`, only when a `UserContextResolverInterface` other than `NullUserContextResolver` is bound at compile time: `UserContextMiddlewarePass` (`@internal`, before `MessengerPass`, after `ProfilingMiddlewarePass`) puts it right before `dispatch_after_current_bus` on every bus, wherever the resolver was bound, and removes the definitions otherwise. With the null resolver every stamp would be `null`, which a host reads as no stamp, so the stack stays FrameworkBundle's
6. `dispatch_after_current_bus`
7. `middag_user_context_frame`, with 5 and under the same condition
8. `decode_failed_message_middleware` (8.1 only)
9. `failed_message_processing_middleware`
10. `send_message` (`allowNoSenders = true`)
11. `handle_message` (`allowNoHandlers = false`)

An adapter adds a middleware by defining `messenger.middleware.<id>` and inserting `['id' => '<id>']` into the `messenger.bus.default.middleware` parameter, between `failed_message_processing_middleware` and `send_message`, where FrameworkBundle puts a configured middleware, after `MessengerConfigurator::configure()` and before `MessengerPass` reads it. That is the extension point for adapters; `BusOptions` has no middleware hook.

A message with no route is handled inline: that is the sync path. 8.1 passes the `handle_message` argument by key `index_1`, because its constructor has the clock as the third argument; 7.4 passes it by position. The configurator picks the form by class check.

`MessageBusFactory` is the same stack assembled in plain PHP, for code that has no compiled container. It keeps Symfony's `RejectRedeliveredMessageMiddleware`: it wires no retry and no failure transport, so counting a lost delivery there would remove the message. Its signature is `create(HandlersLocatorInterface $handlers, ?SendersLocatorInterface $senders = null, ?EventDispatcherInterface $dispatcher = null, iterable $middleware = [], ?UserContextResolverInterface $userContext = null): Symfony\Component\Messenger\MessageBus`. It passes the dispatcher to `SendMessageMiddleware` and omits that middleware when there are no senders. With senders and a resolver it adds `UserContextMiddleware` and `UserContextFrameMiddleware` at the places the container puts them, with a frame of that bus; without either, none, as before. The compiled container never calls it.

### Extension seams of the transport layer

An extension of the messenger layer uses the two seams Symfony offers, and the `2.0.0` contract promises only those (API-STABILITY.md, Bus and scheduler):

1. The options declared for a transport in `TransportOptions::$options` reach the transport factory unchanged, plus `transport_name` (the options win when they already set it), as `framework.messenger.transports.<name>.options` does in FrameworkBundle.
2. `messenger.transport_factory` is a decoratable id. It is Symfony's `TransportFactory` over `tagged_iterator('messenger.transport_factory')`; a decorator receives every `createTransport()` call before the chain chooses a factory by `supports()`, so it may change the DSN or add options for transports of any factory.

The arguments of a built `messenger.transport.<name>` definition are not part of the contract. A consumer that needs another option declares it in `TransportOptions`; one that picks the broker or keeps a credential out of the dumped container at run time decorates the factory.

### Routing

- Routing is `#[AsMessage(transport: 'async')]` on the message class, read by `SendersLocator::getSenders()`. The attribute is repeatable, so a class may name several transports. A class that cannot carry the attribute (a vendor message) is routed through `MessengerOptions::$routing`, which fills the first argument of `messenger.senders_locator`.
- No attribute and no route means sync. Whether work is inline or queued is decided by routing, never by the caller: there is one dispatch call, `MessageBusInterface::dispatch()`.
- `Middag\Framework\Bus\DependencyInjection\MessageRoutingPass` fails the compile, naming the class, when:
  - a message tagged `messenger.message` names a transport that is not configured (Symfony fails later, on the first dispatch);
  - a message routed to a transport whose serializer is `CommandSerializer` does not implement `CommandInterface`;
  - a `scheduler.task` tag with `transports` names a transport whose serializer is `CommandSerializer`: what reaches that transport is a `ServiceCallMessage` or a `RunCommandMessage`, which the serializer refuses (`AddScheduleMessengerPass.php:76-82` on 7.4, `:85-91` on 8.1; `RedispatchMessageHandler.php:26-28` on both);
  - a `messenger.receiver` that is not synchronous (`sync://`) has neither its own `failureTransport` nor `MessengerOptions::$failureTransport`: without one the `Worker` rejects an unrecoverable message and it is lost.
- The definition `messenger.bus.default` and the worker factory carry the tag `middag.host_entry` (FW-022), so host code outside the container reads them by id. The alias `messenger.default_bus` carries no tag, because an alias cannot carry one (FW-022); a host reads `messenger.bus.default`.

### Serialized-payload contract

- `CommandInterface` is the serialized-payload contract and nothing else: `toPayload(): array` (primitives only) and `static fromPayload(array $payload): static`. A message that only runs inline does not implement it.
- `AbstractCommand` is not part of the framework: a command is a plain class that implements `CommandInterface`, and `#[RecurringCommand]` is the attribute that declares its schedule.
- `ProfilingMiddleware` stays under its name. It records the message class and handling duration into `ProfileCollectorInterface`, which Symfony's `TraceableMiddleware` (it needs the Stopwatch and debug mode) does not. It is registered as `messenger.middleware.middag_profiling` and listed first in the stack when the profiler is enabled.
- `UserContextStamp`, `UserContextResolverInterface` and `NullUserContextResolver` carry the user id as `int|string|null`: `UserContextStamp::getUserId()` returns that type, so a host with string ids keeps them.
- `Impersonation` carries who acts while a person acts as another one, and the limit of that entry. `UserContextResolverInterface::getImpersonation()` answers it and `UserContextStamp` takes it beside the user id, which is the one of the other person.

### Who stamps the user context

**What the stamp means, on every host.** A `UserContextStamp` with an id runs the message as that user. `null`, explicit or by the absence of the stamp, runs it with no user: anonymous, with no capability. Running as the system or as an administrator is never implicit. A handler that needs a privilege takes it explicitly through the host's API, or the code that dispatches stamps a specific id. A stamp with an `Impersonation` runs as that user within the limit it carries: the host rebuilds the limit, and refuses the message when it cannot, so it never runs without it. The receiving side is the host's: the framework carries the stamp, and a host applies it while handling (MDL-027 items 5, 12, 17 and 17a). A host whose task runner sets a user of its own (Moodle's cron user) clears it for a message with no user.

**The sending side.** `messenger.middleware.middag_user_context` (`Middag\Framework\Bus\Middleware\UserContextMiddleware`, `@internal`) adds the stamp. It sits right before `dispatch_after_current_bus`, so it reads the context at the moment of the dispatch: `dispatch_after_current_bus` holds a nested dispatch until the current handling has finished, when that context is gone. The handling in progress is kept in one service per process, `middag.bus.user_context_frame` (`UserContextFrame`, `@internal`), shared by every bus, so a handler that dispatches on another bus inherits too. For each envelope:

1. An envelope that carries `ReceivedStamp` is never stamped. While it is handled, its `UserContextStamp`, or `null` when it has none, is the context of a new frame, dropped in a `finally`; a nested received envelope (a `sync://` transport) has its own.
2. An envelope that already carries a `UserContextStamp` keeps it, `UserContextStamp(null)` included: that is how code inside a user's request dispatches as nobody. The stamp also opens a frame while the envelope is handled here, so a dispatch nested in a synchronous handling inherits it. The frame is opened twice: around the rest of the stack, so the dispatches `dispatch_after_current_bus` releases after the handling still see it, and again by `messenger.middleware.middag_user_context_frame` (`UserContextFrameMiddleware`, `@internal`, right after `dispatch_after_current_bus`) where the envelope is actually handled, so an envelope held by `DispatchAfterCurrentBusStamp` runs in its own context, not in the one around the release. A received envelope is framed the same way.
3. An envelope that no sender takes (`messenger.senders_locator` returns none for it, with `TransportNamesStamp` honoured) is not stamped, and the resolver is not called: it is handled in this process, under the same user, and reading the resolver may have a side effect.
4. Inside a frame, an envelope that is sent gets the frame's context: the user id and, when a person acted as that user, the `Impersonation` beside it. The resolver is not asked: a worker's process user (Moodle's cron user, a CLI) is not who asked for the work.
5. Otherwise, the envelope gets `UserContextStamp($resolver->getCurrentUserId(), $resolver->getImpersonation())`, `null` included. An exception of the resolver propagates, and nothing is sent. The middleware gets the resolver as a closure and builds it only here, so a worker that handles received envelopes never builds it.

What follows from it:
- A retry (`SendFailedMessageForRetryListener`) and the failure transport (`SendFailedMessageToFailureTransportListener`) send the received envelope through the sender, outside the bus, so its stamp is the original one. `messenger:failed:retry` dispatches with `ReceivedStamp` (rule 1), so the handler and what it dispatches run as the original user, not as whoever runs the command.
- A scheduled message (`schedule://<name>`, `#[AsCronTask]`, `#[AsPeriodicTask]`, `#[RecurringCommand]`) and `middag:recurring:run` arrive with `ReceivedStamp` and no stamp: any dispatch made while handling them carries `UserContextStamp(null)`. A scheduler redispatch (`transports`) is such a dispatch up to Symfony 8.1; from 8.2 the scheduler yields the message with a `RedispatchStamp`, and the received envelope is sent as it is, with no stamp (rule 1). Either way it runs with no user.
- On the CLI, outside a received envelope, the resolver answers. `getCurrentUserId()` returns `null` where no user asked for the work (a CLI, a cron or scheduler run). The standalone composition's resolver answers `null` when there is no request, without building the authenticator, whose native session the CLI SAPI refuses; inside a request, `SessionAuthenticator` reads no session the request does not name, and never starts one. A host adapter's resolver must answer `null` there too.
- A batch handler (`BatchHandlerInterface`) flushes inside the frame of one message of its batch: the one whose handling filled the batch, or, when the `Worker` flushes with `FlushBatchHandlersStamp`, the received envelope it dispatches again for that handler (the last one it holds, with its `ReceivedStamp` and its stamp). Either way the context is one item's user, not the batch's, so a batch handler that dispatches stamps each dispatch explicitly, per item, with the user of the item it comes from (or `null`).
- The stamp is the user who asked, at the moment of the dispatch. A permission revoked between the dispatch and the handling is not seen by the stamp: a handler of a sensitive action checks the capability again when it runs.
- Code that switches the host's global user (`wp_set_current_user()`, Moodle's `\core\session\manager::set_user()`) before a dispatch passes the stamp explicitly, because the resolver reads the host's current user.
- Work of the system (a migration, a cleanup that no user asked for) dispatches with `UserContextStamp(null)` explicitly, so it does not take the user of the request it runs in.
- `MessageBusFactory::create()` takes the resolver as its last, optional argument (see above).
- The standalone composition binds its resolver over its authenticator (FW-025), so a message a logged-in user sends runs as that user where the stamp is applied. With no host to apply the stamp on the receiving side, its resolver reads the frame first: while an envelope is handled, `getCurrentUserId()` returns the frame's context, `null` included, and the authenticator's user only outside a frame. A handler that a `sync://` transport runs inside a request therefore sees the user the message was sent for, not the user of the request, as on Moodle and WordPress, where the stamp is applied on receipt.
- `MessageBusFactory::create()` keeps its frame inside the bus it builds, and no resolver given from outside reads it. On that path, a handler that a `sync://` transport runs inside a request and that asks a request-bound resolver gets the request's user, not the stamp's. The stamp and what the handler dispatches are still right (rule 4). The factory serves code without a compiled container, which has no host applying the stamp either; such code carries the user in the message, or does not route work whose user matters to `sync://`.
- Limits, each failing toward no user: a dispatch after the session of the request was saved (`kernel.terminate`, or after the save listener on the response of the login, before the browser has the cookie) is stamped `null`; a resolver bound by decorating the null one is not seen by the pass, which decides before decoration, so bind the resolver itself; the frame is one per process, so a host that interleaves handlings in fibers is not covered.

### Serialization

`Middag\Framework\Bus\Command\CommandSerializer` is the serializer of every transport (`messenger.default_serializer`). It encodes the payload as JSON and writes the class name in the `type` header. Rules:

- **Contract.** `encode()` accepts a message only if it implements `CommandInterface`, otherwise it throws `MiddagInfrastructureException`. The one other input is the 8.1 envelope that wraps a decode failure (`MessageDecodingFailedException`): `encode()` re-emits the `body` and the headers (`type` and `Content-Type` included) of its `encodedEnvelope` as they were read, plus the stamps of the list below, as Symfony's `Serializer::encode()` does (8.1 `Serializer.php:174-206`). The body is copied as a string and never decoded, so a row that cannot be decoded reaches the failure transport instead of failing the send. `decode()` accepts a `type` header only if the class is a subclass of `CommandInterface`. Nothing is `unserialize()`d and no other class is instantiated.
- **Stamps.** A closed list is written and read, each under a stable alias in the header `X-Message-Stamp-<alias>`; the alias is the only key read, a FQCN key is ignored, and any stamp outside the list is neither written nor read back.

  | Alias | Stamp | Content |
  |---|---|---|
  | `redelivery` | `RedeliveryStamp` | `retryCount` (int), `redeliveredAt` |
  | `delay` | `DelayStamp` | `delay` in milliseconds (int) |
  | `error-details` | `ErrorDetailsStamp` | `exceptionClass`, `exceptionCode` (`int\|string`), `exceptionMessage` (a fixed message with a reference, never the text of the exception, amendment of 2026-12-22), of the last failure only; no `FlattenException`, so no trace is stored |
  | `sent-to-failure-transport` | `SentToFailureTransportStamp` | `originalReceiverName` |
  | `transport-names` | `TransportNamesStamp` | `transportNames` |
  | `bus-name` | `BusNameStamp` | `busName` |
  | `user-context` | `UserContextStamp` | `userId` (`int\|string\|null`; any other type or an empty string is refused, as FW-020 defines). When a person acted as that user, also `actorId` (`int\|string`) and `limit` (named identifiers); with one of the two missing or malformed, the row does not decode |
  | `first-dispatch` | `FirstDispatchStamp` | `at`, in seconds of the Unix epoch (int); only the last one is written |
  | `request-id` | `RequestIdStamp` | `id` of the request that sent the message (amendment of 2026-12-28). A value that is not a valid id is dropped, and the message is kept |
  | `turn` | `Bus\Schedule\TurnStamp` (`@internal`) | `id` of the declaration and `number` of the run, both hexadecimal (amendment of 2026-12-30). One that is not valid is dropped, and the message is kept |
  | `handled` | `HandledStamp` | `handlerName` only: the result is not written and is `null` when read |

  The four first rows are the stamps that the official retry and failure listeners add: `SendFailedMessageForRetryListener` adds `DelayStamp` and `RedeliveryStamp`, `FailureDetailsListener`, in the place of `AddErrorDetailsStampListener`, adds `ErrorDetailsStamp`, `SendFailedMessageToFailureTransportListener` adds `SentToFailureTransportStamp`, `DelayStamp(0)` and `RedeliveryStamp(0)`. Without them a retry on a serialized transport loses its attempt count.

  `handled` is what keeps a retry from repeating a handler that already succeeded: `HandleMessageMiddleware` skips every handler whose name is in a `HandledStamp` (7.4 `HandleMessageMiddleware.php:58-59, 139-147`; 8.1 `:60-61, 141-149`), and Symfony's own serializer writes the stamp with the name only (7.4 `Serializer.php:152-153`; 8.1 `:191-192`). A message with two handlers therefore runs the first one once, though the second one fails and is retried.
- **`in-memory://` with `serialize`.** `TransportMessageIdStamp` is not in the list, and `InMemoryTransport` acks and rejects by it (`InMemoryTransport.php`, `ack()` and `reject()` read the stamp the transport itself added on `send()`). With `in-memory://?serialize=true` the transport round-trips every envelope through the serializer, the stamp is dropped on the way back, and the first ack fails at runtime. The standalone composition refuses that pairing when it checks the DSNs (`StandaloneApp::checkTransports()`), naming the transport, so the configuration fails at boot instead of at the first ack. The flag is read the way `InMemoryTransportFactory` reads it (`parse_str()` then `FILTER_VALIDATE_BOOL`), so `serialize=1` and `serialize=on` are refused like `serialize=true`. `in-memory://` without the flag keeps the envelope as an object and is unaffected, and a transport that names a serializer of its own is left alone.
- **Types.** `int|string` values survive the round trip as they were written: JSON keeps `1` and `"1"` apart, and no code casts an id.
- **Failure.** Every `decode()` failure is a `MessageDecodingFailedException`, with the cause as `previous` and without the raw row.
- **Handling of a failed decode.** On 8.1 the receiver wraps the failure in an envelope and `DecodeFailedMessageMiddleware` decodes again; an undecodable row goes to the failure transport as unrecoverable, with its original body and `type` re-emitted by `encode()` (Contract), and `DoctrineReceiver` does not delete it before that (8.1 `DoctrineReceiver.php:152-159`, `CHANGELOG.md:9`). On 7.4 `DoctrineReceiver` rejects the row and rethrows, so `Worker::run()` ends for that process and the supervisor restarts it. The row is lost there: it does not reach the failure transport, and the error that ends the worker is all that is left of it (limit, 2026-12-29). What takes it there is a middleware and an exception with the row inside, which 7.4 does not have and the framework does not copy; use Symfony 8.1 where a row that cannot be read has to stay. A host receiver follows neither: it rejects the row, logs it and returns nothing for it (see Host contract).

`Middag\Framework\Bus\Transport\DoctrineTransportFactory` implements Symfony's `TransportFactoryInterface` for the `doctrine://` DSN (`doctrine://default?table_name=queue`). It parses the DSN with the bridge's `Connection::buildConfiguration()` and builds the bridge's own `DoctrineTransport` (`PostgreSqlConnection` on PostgreSQL unless `use_notify` is false) over the container's single DBAL `Connection`, with the serializer it is given. The only connection name it accepts is `default`. It is registered (tag `messenger.transport_factory`) only when `doctrine/dbal` and `symfony/doctrine-messenger` are installed; `missingReason()` names the missing package. The transport is the bridge's `DoctrineTransport`, with one rule more since the amendment of 2026-12-24: only the worker that holds a message finishes it (Deliberate exceptions). `messenger_messages` holds a row only while the message is in flight, with the bridge's columns and no other.

### The worker

`Middag\Framework\Bus\Worker\WorkerFactory` (`final`, `@api`, service id `middag.worker_factory`) builds a `Worker`.

```php
final class WorkerFactory
{
    /** @param array<string, ReceiverInterface> $receivers by transport name */
    public function create(array $receivers, WorkerRunOptions $options): Worker;

    /** create() followed by Worker::run($options->toRunOptions()) */
    public function run(array $receivers, WorkerRunOptions $options): void;

    /** Receivers resolved from messenger.receiver_locator, by transport name. */
    public function receivers(string ...$names): array;
}

final readonly class WorkerRunOptions
{
    public function __construct(
        public ?int $messageLimit = null,
        public ?int $memoryLimit = null,     // bytes
        public ?int $timeLimit = null,       // seconds
        public ?int $failureLimit = null,
        public bool $stopWhenIdle = false,
        public int $sleepMicroseconds = 1_000_000,
        public array $signals = [],          // list<int>, e.g. [SIGTERM, SIGINT]
    ) {}

    /** @return array{sleep: int, time_limit: ?int} */
    public function toRunOptions(): array;
}
```

- Each call builds a new `Worker`, because `stop()` is final for an instance. The `Worker` receives the shared `event_dispatcher` service (FW-007), as it does under Symfony's console command.
- The official listeners (`SendFailedMessageForRetryListener` at priority 100, `FailureDetailsListener` at 200 in the place of `AddErrorDetailsStampListener`, `SendFailedMessageToFailureTransportListener` at -100) are tagged `kernel.event_subscriber` by the definitions above, so the shared dispatcher already holds them. `run()` adds the per-run listeners to that dispatcher before `Worker::run()` and removes them in a `finally`, by instance: `ResetServicesListener` (-1024, after each handled message; it also resets on `WorkerStoppedEvent`, and on 8.1 resets every message because its interval defaults to 1), the limit listeners the options ask for (`StopWorkerOnMessageLimitListener`, `StopWorkerOnMemoryLimitListener`, `StopWorkerOnFailureLimitListener`) and `StopWorkerWhenIdleListener` when `stopWhenIdle` is true. A counter therefore never carries into the next tick, and a run that throws leaves no listener behind.
- **Time limit.** The factory always passes `time_limit` to `Worker::run()` (symfony/messenger 7.4.10 and later). There is no branch on the installed version.
- **Official listeners per run.** The factory adds a fresh `StopWorkerOnCustomStopExceptionListener` and `ResetMemoryUsageListener` to every run, so a worker built over a dispatcher without the container stops on a `StopWorkerExceptionInterface` too. The copies of both on the shared dispatcher are detached for the run and restored afterwards, because the stop listener keeps its stop flag.
- **Idle stop.** `Middag\Framework\Bus\Worker\StopWorkerWhenIdleListener` subscribes to `WorkerRunningEvent`. When `isWorkerIdle()` is true it calls `$event->getWorker()->stop()`. The worker checks `shouldStop` right after that event and skips its sleep, so one call drains the receivers and returns. Symfony has no such listener and `messenger:consume` has no such option.
- **Services reset.** The reset listener takes any `Symfony\Contracts\Service\ResetInterface`. The framework defines `services_resetter` with the class of the installed line (`Symfony\Component\DependencyInjection\ServicesResetter` on 8.1, `Symfony\Component\HttpKernel\DependencyInjection\ServicesResetter` on 7.4) and registers that line's `ResettableServicePass`, so services tagged `kernel.reset` are reset between messages. The Worker path uses Symfony's `Messenger\EventListener\ResetServicesListener` on `WorkerRunningEvent` and `WorkerStoppedEvent`. The HTTP terminate listener of FW-016 (`HttpResetServicesListener`) is never registered in a worker.
- **Retry.** The strategy is Symfony's `MultiplierRetryStrategy`, configured per transport. Attempt state is the `RedeliveryStamp` count that the transport carries and the transport's own ack and reject. There is no attempt store, no attempt stamp and no heartbeat. **A lost delivery is a failed attempt** (amendment of 2026-12-24). When `doctrine://` offers a message again because its worker stopped or took longer than `redeliver_timeout`, the next worker does not run the handler: it fails the attempt with `LostDeliveryException` (`@internal`), and the retry listener sends the message again, with its delay and its count, or to the failure transport. It is what Symfony does for AMQP, and the count is still the `RedeliveryStamp` alone. A message read from a failure transport is delivered again with nothing counted, because a person repeated it knowing that the work may have run. What comes after a lost delivery is for the type to say; see Delivery of each type. Work that runs outside a `Worker` (an outbox drained by a cron task) keeps its own record in the code that owns it.
- **What is repeated and fails again stays in the failure transport** (amendment of 2026-12-28; before, a failure there removed the message). Symfony removes it once the retries of that transport are spent, and at the first failure that is not tried again, so the record went away with the attempt to fix it. `Bus\Worker\FailedMessageKeeper` (`@internal`, `middag.bus.failed_message_keeper`) sends it back, with the wait of that transport's retry strategy, before the worker removes the copy that failed. A message leaves the failure transport when it works, when a person removes it, or for the failure transport of that transport, when it has another. The wait is 30 seconds for a failure transport that names none, because no list shows a delayed message. A worker that reads the failure transport all the time repeats each message at that pace, without end: a failure transport is for `messenger:failed:retry`.
- **Delivery of each type** (amendment of 2026-12-28). A type declares two things with `#[Delivery(onLost, deadlineSeconds)]`: what happens when its delivery is lost, and its total time. `DeliveryPolicies` answers for a message, in this order, each part by itself: what the application declares (`MessengerOptions::$delivery`, or the `delivery` option of `StandaloneApp`), the attribute, the default, which is to repeat, with 3 days.
  - **`OnLost::Hold`.** A lost delivery has no other attempt. It ends as `HeldDeliveryException` (`@internal`) in the failure transport, and a person decides. A failure that the handler told is still tried again: the worker knows how it ended.
  - **Total time.** `DeliveryListener` (`@internal`, service `middag.bus.delivery_listener`) writes a `FirstDispatchStamp` when a message is sent, and the retries keep it. A message that arrives without it, from an earlier version or from a bus built by `MessageBusFactory`, gets one at its first reading. A delay that the sender asked for is not counted. A message past its total time does not start: it ends as `DeliveryDeadlineException` (`@internal`) in the failure transport. What a person repeats from there runs.
  - **A wait that is not a failure,** such as a copy that waits for another run of the same job, does not use up that time: whoever sends it back adds, on `WorkerMessageFailedEvent` and before the retry listener (priority above 100), a `FirstDispatchStamp` later by the wait. The last one counts.
  - **Notice.** A type that declares nothing about a lost delivery, and that is tried again, is named in the log as a `warning`, once for each type and process.
  - **Where.** The middleware `reject_redelivered_message_middleware` decides, so it holds for `doctrine://`, for AMQP and for each host that runs a `Worker`. A host whose queue finds the lost delivery by itself asks `DeliveryPolicies`.
- **Time of one delivery** (amendment of 2026-12-28). `Middag\Framework\Bus\Contract\DeliveryTimeInterface` has one method, `extend(int $seconds): void`: a handler that runs for long keeps its message for at least that time from now, and never for less than it already has. A value below 1 is refused. The container binds `WorkerDeliveryTime` (`@internal`), which calls `Worker::keepalive()` of the workers that are running, so the way is Symfony's own and a host adds nothing but `KeepaliveReceiverInterface` on its receiver. The request for a message of a failure transport goes to that transport, from `messenger.receiver_locator`, because `messenger:failed:retry` gives the worker a receiver of one message with no keepalive. Where nothing takes the message back (a receiver without that interface, a handler that runs in the request), the call does nothing. It does not promise that one process alone has the work. On `doctrine://` the request may be longer than `redeliver_timeout`: `ClaimingConnection` writes a `delivered_at` that has not come yet, where the bridge refuses. The refusal stays for a request above the limit that comes when another worker already has the message. On MySQL and PostgreSQL the request goes through a connection of its own, opened at the first one and closed with the message: the other workers see it at once, also when the handler has a transaction open, and `lastInsertId()` of the handler does not change. On SQLite, which has one writer at a time, it goes through the connection of the domain, and a transaction that is undone takes the new time back: every time of one delivery counts as its own, and the worker still finishes its message.
- **A long work keeps its message by itself** (amendment of 2026-12-28). Where PHP has `pcntl`, `messenger:consume` renews the message in hand at each 60 seconds, with Symfony's own alarm. The alarm starts with the message and stops with it (`KeepAlive`, `@internal`), so work shorter than a minute never sees a signal. It stops when the total time of the type is over: work that hangs does not hold its message for ever. `--keepalive=<seconds>` takes the place of it, and `--keepalive=0` turns it off. What it does not cover: PHP without `pcntl`, a host tick, and one single call that blocks for longer than `redeliver_timeout`, because PHP only attends to the signal between two instructions. There the handler asks for time with `DeliveryTimeInterface`, or `redeliver_timeout` goes up. On MySQL and PostgreSQL the renewal waits for a lock for 1 second: a handler that holds the row of its own message, inside a transaction, would wait for the renewal while the renewal waits for it. That renewal is lost, with a line in the log. Before each message the worker takes `SIGALRM` back, because a handler with a limit of its own may have left its handler there.
- **The id of the request** (amendment of 2026-12-28). A message sent while there is an id gets a `RequestIdStamp`, on `SendMessageToTransportsEvent`, and the retries keep it. In the worker, that id is the one of the process from `WorkerMessageReceivedEvent` until the worker goes on, so the lines about a failure have it too; after it, the id of before is back. A message with no stamp gets an id of its own. An old worker ignores the stamp. It is an event listener and not a middleware, because the lines of the worker are written after the bus returned.
- **Recoverable errors.** `RecoverableMessageHandlingException` is retried whatever `max_retries` says: always on 7.4, and on 8.1 unless the exception is built with `forceRetry: false`. A handler that needs a bound on 8.1 passes that argument; on 7.4 it throws a plain exception and lets the strategy count.
- **Signals.** `WorkerRunOptions::$signals` (`list<int>`, default `[]`) names the signals that stop the run. With a non-empty list, `run()` enables asynchronous signals for the run, installs through `pcntl_signal()` one handler per signal that calls `stop()` on that run's `Worker`, and restores the previous handlers in the `finally`; without `pcntl` a non-empty list throws `LogicException`. A tick passes none, so a Moodle or WordPress tick installs no handler. A long-running host worker (a `cli/worker.php` script) passes its signals. The console command of the standalone composition (FW-025) uses Symfony's own `SignalableCommandInterface`, which calls `stop()` the same way (7.4 `ConsumeMessagesCommand.php:322-347`; 8.1 `:358-383`).

### Console commands of the worker and the scheduler

- `messenger:consume` is `Middag\Framework\Bus\Console\ConsumeMessagesCommand` (`@api`), Symfony's command with one more option, `--stop-when-empty`: the run adds `StopWorkerWhenIdleListener` for its duration, so the worker stops as soon as a round finds nothing to handle and one call drains the receivers. Every other option and argument is Symfony's. `MessengerConsoleCommands` registers it under FrameworkBundle's id.
- `middag:recurring:run <recurring>` is `Middag\Framework\Bus\Console\RunRecurringCommand` (`@api`). It builds one `#[RecurringCommand]` from its catalog entry, named by its class or by a short class name that is unique in the catalog, and dispatches it with a `ReceivedStamp`, so it is handled in this process and never sent to a transport, as Moodle's `scheduled_task.php --execute` runs a task. **It takes the turn of the schedule** (amendment of 2026-12-28), through `Bus\Contract\RecurringTurnInterface`, which the host's own scheduler asks too: over a run that did not end it does nothing, says so and answers 3. A time that comes while it runs is skipped, as over any other run. With no turn bound, it runs at once. The log says who asked: the `--by` option, or the system account of the process. A class declared more than once is not chosen in silence, as before: the error lists each declaration with its id (`RecurringCommandDeclaration::id()`), and `PruneCommand#1f2e3d4c` names one. `RecurringCommandPass` registers it (`RecurringCommandPass::RUN_COMMAND_ID`) when the builder has a `MessageBusInterface` and no service of that id.
- **`messenger:failed:retry` takes the turn too** (amendment of 2026-12-30). `Bus\Console\RetryFailedMessagesCommand` is Symfony's command, and `Bus\Schedule\RepeatedTurn` takes the turn when the person chose to repeat the message, before the worker handles it, and gives it back when the work ends. Over a run that did not end it touches nothing: the message keeps its id in the failure transport, and the command answers 3. The turn is the one of the declaration that `TurnStamp` names; without it, the ones of the declarations that build a command with the very same payload, or all of the class. A time that passed meanwhile counts as run (`ScheduleTurns::covered()`) only for a declaration whose command ran, and only when it ran well: a turn that was taken because no declaration fits, or in vain, goes back with `Bus\Schedule\TurnWithoutRun`. `--redispatch` of Symfony 8 is refused for a recurring command, because the message would enter its queue with no turn. A worker on the failure transport takes no turn. Test: `tests/Bus/Console/RetryFailedMessagesCommandTest`.

### Compile-time readers for adapters

An adapter's compiler pass that checks the composition reads it through two `@api` readers and never through the parameters and definition arguments the framework writes, whose shape may change in any release:

- `MessengerTopology::fromContainer(ContainerBuilder): list<TransportDeclaration>` gives each transport's name, DSN, options, serializer, failure transport and whether it is synchronous. `MessengerConfigurator::configure()` records them before the compile in a build parameter (`.middag.messenger.transports`), so the reader answers in every compiler pass before `TYPE_AFTER_REMOVING`; `DropTransportsParameterPass` then removes the parameter, so a DSN with a credential never reaches `getParameter()` or the dumped container. The reader fails closed: with a transport receiver in the builder, a missing topology, a transport without an entry or without a non-empty DSN, or a read after the parameter was removed throws a `LogicException`; it returns an empty list only when the builder has no transport (the scheduler's receivers aside).
- `RecurringCommandCatalog::declarationsFrom(ContainerBuilder): list<RecurringCommandDeclaration>` gives the recurring commands. `RecurringCommandPass` writes the catalog in `TYPE_BEFORE_OPTIMIZATION` at priority 10, so an adapter pass reads it there at a lower priority, or in a later pass type. A read before the pass ran throws a `LogicException`, so a check registered too early fails instead of seeing no command; the list is empty only on a builder without the pass.

### Host contract

A host (Moodle, WordPress) has its own queue and its own task runner. It plugs into the Symfony worker in three parts.

1. **Host transport.** A class in the host adapter implements Symfony's `TransportInterface`. It is registered as `messenger.transport.<name>` and tagged `messenger.receiver` with `alias`, so the senders locator, the retry strategy locator and the failure transport resolve it by name. `send()` honours `DelayStamp`; `get()` yields only messages that are due. The adapter also registers a durable failure transport, a `ListableReceiverInterface` so that `messenger:failed:*` can read it, and names it in `MessengerOptions::$failureTransport`. The key of the receiver in `WorkerFactory::run()` is the alias registered with `messenger.receiver`, because the retry and failure listeners resolve the transport by that name.
2. **Host receiver, per tick.** The host entry point (a Moodle scheduled task, an Action Scheduler action) calls `WorkerFactory::run(['<name>' => $receiver], new WorkerRunOptions(stopWhenIdle: true, timeLimit: N))` over its `ReceiverInterface`. The receiver:
   - yields due messages and nothing else;
   - removes the message from the host queue on `ack()` and on `reject()`;
   - rejects an undecodable row itself, logs it with the transport name and row id, and does not yield it;
   - never calls `exit` or throws out of `get()` for a row-level problem;
   - when the retry or failure send throws, the row is not acked and becomes due again; the exception ends the tick.
3. **Host task base.** A task that carries one envelope (Moodle `adhoc_task`, an Action Scheduler action) runs `WorkerFactory::run()` over a receiver that yields that envelope once. **The task never rethrows, except in two cases: when the retry or failure send fails, where the original stays unacknowledged and is redelivered, and when the host cannot boot the plugin before the Worker runs.**
   - `UnrecoverableMessageHandlingException` (alone or inside `HandlerFailedException`): `SendFailedMessageToFailureTransportListener` sends the envelope to the failure transport, and the task completes.
   - `RecoverableMessageHandlingException`, or any exception the retry strategy accepts: `SendFailedMessageForRetryListener` sends the envelope to the host transport again with `DelayStamp` and `RedeliveryStamp` (a new task), the `Worker` acks the original, and the task completes.
   - An exception the strategy refuses, or one raised once `max_retries` is spent: failure transport, and the task completes.
   - If the retry or the failure transport cannot be written, the exception is not swallowed: it propagates as in Symfony's Worker, the original message is neither acked nor rejected, and it stays for redelivery. In a one-envelope host task that redelivery is the host's own retry of that task (the first of the two cases where the task rethrows), logged at critical level with the message class and the transport message id.
   - **A host boot that fails is the second rethrow case.** Nothing was decoded, and there is no container, no logger from it and no failure transport, so the task rethrows the boot exception and logs one `critical` line through the fallback error-log logger (FW-015), built without the container, with the task id and the exception class. Within one process the adapter remembers the failed boot (FW-016), so later tasks of that plugin rethrow it without booting again and the `critical` line is written once. A boot failure of one plugin does not stop the tasks of another, because each task boots its own plugin's kernel. What happens next is the host's own behaviour: Moodle reschedules the adhoc task with the fail delay up to the host's own attempt limit. After the last attempt the task no longer runs and its row stays in the host queue until the host's failed-task retention ends (12 attempts and four weeks in Moodle 4.5; the adapter's record gives the numbers per version), so a boot failure that outlasts both loses the message, with no row in the failure transport. The message is not safe from a lasting boot failure.

   Outside those two cases, the host's own retry (the Moodle fail delay) never fires and never duplicates Symfony's.

Both parts are proven by abstract test cases that the framework ships in its conformance kit (FW-024), in `Middag\Framework\Bus\Conformance`. Each has the factories a host fills in:

| Kit class | Factories | Cases |
|---|---|---|
| `HostReceiverConformanceTestCase` | `createReceiver(): TransportInterface` (the host transport, receiver and sender, because the kit sends retries through the same object) over an empty host queue, `enqueue(Envelope $envelope, int $delayMs = 0): void`, `pendingCount(): int`, `insertUndecodableRow(): void`, `loggedMessages(): array` (what the receiver logged, to see the poison-row record); the receiver also implements `SenderInterface`, because the kit sends retries through it; `transportName(): string` is overridable | drain and exit, a delayed message is not yielded early, retry through `WorkerFactory`, failure transport, poison row rejected and logged, `ack()` and `reject()` empty the queue |
| `HostTaskFailureSemanticsConformanceTestCase` | `runTask(Envelope $envelope): void` (the host task over one envelope), `runTaskWithFailingBoot(Envelope $envelope): void` (the same task over a plugin whose boot throws), `hostQueue(): list<Envelope>`, `failureTransport(): InMemoryTransport`, `retryStrategy(): RetryStrategyInterface`, `failQueueWrites(): void` (the host queue refuses writes, for the re-send failure case), `originalWasSettled(): bool`, `criticalLog(): array` | the cases of the task base above: unrecoverable, recoverable, spent retries, plumbing failure: not acked, rethrown, redelivered; the task never rethrows, except when the retry or failure send fails, where the original stays unacknowledged and is redelivered, or when the host boot fails |

The framework runs them against fixtures in `tests/Conformance/` (`HostReceiverDefaultsTest`, `HostTaskFailureSemanticsDefaultsTest`); Moodle and WordPress extend them.

### Scheduler

The scheduler is `symfony/scheduler`. `symfony/scheduler` and `dragonmantank/cron-expression` are in `require`, and so is `symfony/console`, which the standalone composition uses to expose `messenger:consume`, `messenger:failed:*` and `debug:scheduler` (FW-025).

**`#[AsCronTask]` and `#[AsPeriodicTask]`** are available exactly as Symfony defines them, through `AddScheduleMessengerPass`. They call a service method (`ServiceCallMessage`): the schedule carries a call, not a command. Their `transports` option wraps the call in a `RedispatchMessage`, and the message that reaches the transport is the inner `ServiceCallMessage` (or `RunCommandMessage` for a console command), which `CommandSerializer` refuses. `transports` on `#[AsCronTask]` or `#[AsPeriodicTask]` therefore works only on a transport without `CommandSerializer`, and `MessageRoutingPass` fails the compile otherwise (Routing). A host adapter fails at boot when the container holds a `scheduler.task` tag, because Moodle and WordPress project only `RecurringCommandCatalog` and no process consumes `scheduler_<name>` there; the standalone composition consumes it.

**`#[RecurringCommand]`** dispatches a command object on a schedule. Symfony has no attribute for that, so the name is ours:

```php
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class RecurringCommand
{
    /**
     * @param array<string, scalar|null|list<scalar|null>> $arguments  named constructor arguments
     * @param string|list<string>|null                     $transports redispatch through these transports
     */
    public function __construct(
        public ?string $cron = null,            // '0 3 * * *', '#daily', '@hourly'
        public string|int|null $every = null,   // 3600, '1 hour', 'PT1H'
        public ?string $timezone = null,        // cron only
        public ?string $from = null,            // every only
        public ?string $until = null,           // every only
        public ?int $jitter = null,             // seconds
        public array $arguments = [],
        public string $schedule = 'default',
        public string|array|null $transports = null,
    ) {}
}
```

- Exactly one of `cron` and `every` is set. The constructor throws `InvalidArgumentException` otherwise, and also for `timezone` with `every`, or `from`/`until` with `cron`. `every` takes what `RecurringMessage::every()` takes (seconds, an ISO 8601 duration, a relative date string); `cron` takes what `RecurringMessage::cron()` takes.
- **How the command is built.** The command is constructed through its constructor with the named `arguments`. No service is autowired into a command. The default needs no argument: every constructor parameter that has no default must appear in `arguments`, and each value is a scalar, `null` or a list of those. `RecurringCommandPass` checks this at compile time and throws `LogicException` naming the class and the parameter. A command whose constructor needs a service is not schedulable with this attribute.
- `Middag\Framework\Bus\DependencyInjection\RecurringCommandPass` (`PassConfig::TYPE_BEFORE_OPTIMIZATION`, priority 10) reads the resource tag `middag.recurring_command` with `findTaggedResourceIds()`. For each declaration it validates the cron expression with `Cron\CronExpression::isValidExpression()` (a hashed expression `#...` needs a `Stringable` command, as in `RecurringMessage::cron()`, and is validated by building `CronExpressionTrigger::fromSpec($expression, (string) $command)`), and builds a `RecurringMessage::cron($expression, $command, $timezone)` or `RecurringMessage::every($frequency, $command, $from, $until)`, wrapped in `RedispatchMessage` when `transports` is set, with `withJitter()` when `jitter` is set.
- The pass groups the messages by schedule name into one `Schedule` service per name, with the id `middag.recurring_commands.<name>`, tagged `scheduler.schedule_provider` with `name` (a `ScheduleProvider`). The id differs from `scheduler.provider.<name>`, the id `AddScheduleMessengerPass` gives its own `Schedule` (7.4 `AddScheduleMessengerPass.php:110-122`; 8.1 `:119-131`): when a schedule holds both `#[RecurringCommand]` and `#[AsCronTask]`, that pass decorates the provider of this pass instead of replacing it, and neither pass decorates itself. If a provider with that name already exists (a component's own `#[AsSchedule]` class), the pass decorates it with the mechanism `AddScheduleMessengerPass` uses (`setDecoratedService()`, factory `[.inner, 'getSchedule']`), so the component keeps its provider and gains the declared commands. `AddScheduleMessengerPass` then registers the receiver `scheduler_<name>` over `schedule://<name>`. A scheduled message arrives with a `ReceivedStamp`, so `SendMessageMiddleware` does not route it: the process that consumes `scheduler_<name>` handles the command inline, unless `transports` redispatches it.
- **With no host, one run of each schedule at a time, and one run after the time lost** (amendment of 2026-12-28; before, two processes that consumed one schedule ran it twice, and what was due with no worker running was forgotten). The application says where to keep the turn and the state, with `ScheduleOptions(LockFactory $lock, CacheInterface $state)` in `StandaloneApp`; without it, the schedule does not start.
  - Symfony's own lock, state and `processOnlyLastMissedRun(true)` are set in every schedule, so one process says what is due and several times lost give one run. A provider of the application that has a lock or a state of its own keeps it.
  - That lock ends before a long run does, so each declaration also has a turn (`Bus\Schedule\ScheduleTurns`, `@internal`), taken before the message is handled and given back when the worker acknowledges or rejects it, or closes the transport (amendment of 2026-12-29; until then it was given back when the transport was read again, and the worker of symfony/messenger 8 reads it to the end before it handles the first message). It ends in 1 hour with no news, and each alarm of the worker, or `DeliveryTimeInterface::extend()`, gives it one more hour at least. With a store that sees the death of a process, such as `FlockStore`, the turn of one that died comes back at once; with the others, in that hour. A time that comes while another run has the turn is skipped, with a warning, and does not wait in line.
  - Each reading of the transport gives one run (amendment of 2026-12-29). What else is due waits in the schedule, so a worker that stops after the first run does not lose the others.
  - **A run that goes to a queue has the turn until it ends** (amendment of 2026-12-30; until then the turn was given back when the command was sent, so the next one started while the one before was in the queue or running). The lock of a process cannot say it, because who sends ends first. So `Bus\Schedule\QueuedTurns` writes, at the sending, the number of the run and until when it counts, in a `Bus\Contract\RecurringTurnStoreInterface`, and the message carries the number (`turn`). The next one reads it inside the lock of the process, and is skipped while it counts. The listener of the worker takes it out when the work ends or fails for the last time, only with the same number, so a late delivery does not give back the turn of another run. A failure of the sending takes it out at once.
    - Its time, for work that is lost: the total time of the type, 24 hours at the most, from the last news of the work (received, or tried again, and then after that wait). From the moment a worker has it, 1 hour at the least. When it ends by its time, the log says so.
    - A run sent to more than one transport ends with the last of them. One that `sync://` runs at once is in no queue.
    - What a person repeats from the failure transport takes no turn.
    - A store that does not answer stops no work: the log says it.
    - With no host, the store is the state of `ScheduleOptions`. A host binds its own, and `RecurringCommandPass` puts the rule around its `RecurringTurnInterface`; a container with no store works as before. A host whose scheduler already has the lock calls `QueuedTurns::run()`. One that delivers a lost message again, or gives it up, with no event of a worker says so with `goesOn()` and `ended()`. Its projection sends `RecurringCommandDeclaration::createEnvelope()`, which says what declaration the run is of.
  - A lock on files serves one server only.
- **The zone of an hour that names none** (amendment of 2026-12-28). The container parameter `middag.schedule.timezone` (`RecurringCommandPass::TIMEZONE_PARAMETER`) is that zone. The standalone composition sets it: `UTC`, or its `scheduleTimezone` option, and never the zone of the server. The pass writes it in the declaration, in the `from` and `until` of an interval that name no zone, and in the tags of `#[AsCronTask]` and `#[AsPeriodicTask]`. An adapter that does not set it gets `null` in the catalog and its host decides: Moodle keeps the hour of the server, and WordPress runs a cron expression in UTC.
- **The days when a clock changes** (same amendment). A cron expression with an hour of its own and a zone runs once a day: an hour that does not exist runs at the change, and an hour that comes twice runs the first time. An expression whose hour is `*` or a step of it is an interval, and runs in each hour that passes. `Bus\Schedule\PlaceHourTrigger` (`@internal`) does it, over Symfony's trigger, which runs the second twice.
- **Read API.** `Middag\Framework\Bus\Schedule\RecurringCommandCatalog` (`final`, `@api`, `middag.host_entry`) is built at compile time from the same declarations, so a host reads it without reflection and without a running scheduler:

  ```php
  final readonly class RecurringCommandCatalog
  {
      /** @return list<RecurringCommandDeclaration> */
      public function all(): array;
      /** @return list<RecurringCommandDeclaration> */
      public function forSchedule(string $name): array;
      public function hasCron(): bool;
  }

  final readonly class RecurringCommandDeclaration
  {
      public string $commandClass;
      public string $schedule;
      public RecurrenceKind $kind;          // RecurrenceKind::Cron | RecurrenceKind::Frequency
      public ?string $cron;
      public string|int|null $frequency;
      public ?string $timezone;
      public ?int $jitter;
      /** @var array<string, mixed> */
      public array $arguments;

      public function createCommand(): object;   // the one construction path, shared with the schedule
      public function createEnvelope(): Envelope; // the command with the name of its declaration, for a scheduler to dispatch
      public function frequencySeconds(): ?int;  // null for a calendar interval (months, years)
  }
  ```

- **Host projection.** A host adapter maps the catalog to its own scheduler and, on each firing, dispatches `$declaration->createEnvelope()` on the bus, so routing decides sync or queued:
  - Moodle projects each declaration to a task row that the plugin's hand-written `db/tasks.php` returns. No `db/*.php` file is generated, and a declaration the host cannot express throws when the row is built.
  - WordPress projects `RecurrenceKind::Frequency` with a fixed `frequencySeconds()` to WP-Cron intervals. It **requires Action Scheduler for a cron expression** (`as_schedule_cron_action()`), and checks `RecurringCommandCatalog::hasCron()` when the plugin boots. Without Action Scheduler it throws at boot, naming the command class and the missing package. It never drops a declaration and never fails at the first run. A calendar frequency (`frequencySeconds() === null`) takes the same path.
- A command may carry `#[Exclude]`, `#[When]` and `#[WhenNot]` as any class discovered by FW-022; an excluded class is not scheduled.

### Not in the framework

These types do not exist. The replacement is the Symfony type or the part of this record named in the right column.

| Type | Replacement |
|---|---|
| `AsCommandHandler`, `AttributeHandlersLocator`, `ConventionHandlersLocator` | `#[AsMessageHandler]` and `MessengerPass` |
| `CommandWorker`, `WorkerLimits`, `WorkerHeartbeatInterface` | `WorkerFactory`, `WorkerRunOptions`, the official listeners |
| `Bus/Retry/*` (attempt store, `AttemptStamp`, `AttemptableInterface`, retry policy, `FailureClassifier`, `RedeliveryAttempt`) | `MultiplierRetryStrategy`, `RedeliveryStamp`, the transport's ack and reject |
| `TransportInterface`, `TransportLocator` | Symfony's `TransportInterface`, `messenger.receiver_locator`, `messenger.senders_locator` |
| `MiddagDoctrineTransport` | the bridge's `DoctrineTransport` |
| `InMemoryTransport` | Symfony's `InMemoryTransport` (`in-memory://`) |
| `MessageBus`, `MessageBusInterface` | `Symfony\Component\Messenger\MessageBus` and `MessageBusInterface` |
| `AbstractCommand` | `CommandInterface` |
| `#[Schedule]`, `ScheduleRunner`, `CronFieldMatcher`, `ScheduleReader`, `ScheduleReaderInterface` | `symfony/scheduler`, `#[RecurringCommand]`, `RecurringCommandCatalog` |

A test (`tests/Architecture/NoShadowBusTypesTest`) fails if any of these names appears under `src/` or `tests/`.

## Symfony/Laravel reference

Versions: `symfony/messenger`, `symfony/framework-bundle`, `symfony/scheduler`, `symfony/doctrine-messenger` 7.4.24 and 8.1.12; `symfony/dependency-injection` 7.4.25 and 8.1.13; `symfony/http-kernel` 7.4.25 and 8.1.13; `laravel/framework` 13.45.0 (`Illuminate`, under `src/Illuminate`). Paths are relative to the package. Where the two lines differ the last column says how.

| Framework name | Package | 7.4 | 8.1 | Difference |
|---|---|---|---|---|
| `#[AsMessageHandler]` | messenger `Attribute/AsMessageHandler.php` | 22-52 | 22-52 | none |
| Handler autoconfiguration | framework-bundle `DependencyInjection/FrameworkExtension.php` | 843-854, 812-815 | 757-768, 741-744 | none |
| `#[AsMessage]` | messenger `Attribute/AsMessage.php` | 20-27 | 20-31 | 8.1 adds `serializedTypeName` |
| `#[AsMessage]` autoconfiguration | framework-bundle `FrameworkExtension.php` | 890-892 | 801-804 | 8.1 also tags `messenger.message`; the framework tags it on both lines |
| `MessengerPass::process()` | messenger `DependencyInjection/MessengerPass.php` | 32-53 | 32-55 | 8.1 adds `registerTypeMapping()` |
| `registerHandlers()` | messenger `MessengerPass.php` | 55-238 | 57-240 | none |
| `registerReceivers()` | messenger `MessengerPass.php` | 286-375 | 288-377 | none |
| `registerBusMiddleware()`, `messenger.middleware.<id>` lookup, abstract rule | messenger `MessengerPass.php` | 387-416 (398, 409) | 389-418 (400, 411) | none |
| Pass registration order | framework-bundle `FrameworkBundle.php` | 202-203 | 207-208 | none |
| Fixed definitions (`messenger.*`) | framework-bundle `Resources/config/messenger.php` | 56-259 | 58-279 | 8.1 adds `decode_failed_message_middleware`, `serializer_locator`, the deduplication-release listener; `handle_message` has a clock argument |
| Abstract middleware | framework-bundle `messenger.php` | 61-67, 104-110, 119-120 | 63-70, 107-114, 124-125 | 8.1 adds the clock argument |
| Receiver, retry and rate limiter locators | framework-bundle `messenger.php` | 145-150, 183-200 | 159-164, 197-214 | none |
| Retry and failure listeners | framework-bundle `messenger.php` | 205-226 | 219-245 | 8.1 adds the deduplication-release listener, which the framework does not define |
| Default middleware stack | framework-bundle `FrameworkExtension.php` | 2547-2562 | 2478-2491 | 8.1 adds `decode_failed_message_middleware`; argument key `index_1` |
| Bus registration | framework-bundle `FrameworkExtension.php` | 2600-2610 | 2533-2543 | none |
| Transports, retry strategy per transport | framework-bundle `FrameworkExtension.php` | 2644-2690 | 2577-2625 | 8.1 fills `serializer_locator` |
| Senders locator, failure listeners | framework-bundle `FrameworkExtension.php` | 2731-2781 | 2672-2722 | none |
| Retry defaults | framework-bundle `DependencyInjection/Configuration.php` | 1795-1799 | 1794-1798 | none |
| `SendersLocator`, attribute routing | messenger `Transport/Sender/SendersLocator.php` | 38-104 (86) | 38-104 (86) | none |
| Laravel `Schedule::command()`, `->cron()` | laravel/framework 13.45.0 `Console/Scheduling/Schedule.php:186`, `ManagesFrequencies.php:18` | n/a | n/a | `#[RecurringCommand]` is the attribute form of `command(X::class)->cron()` |
| `Worker::run()` `time_limit` | messenger `Worker.php` | 82, 88-92, 108-112 | 94, 100-104, 120-124 | always used; it exists since 7.4.10, the floor |
| Idle event and stop check | messenger `Worker.php`, `Event/WorkerRunningEvent.php` | Worker 153-157; event 37 | Worker 183-187; event 37 | none |
| `Worker::stop()`, no reset of `shouldStop` | messenger `Worker.php` | 51, 399-404 | 55, 419-424 | none |
| Failure event, retry ack, reject | messenger `Worker.php` | 280-291 | 290-301 | none |
| Laravel `--stop-when-empty`, `--max-time`, `--max-jobs` | laravel/framework 13.45.0 `Queue/Console/WorkCommand.php`, `Queue/Worker.php` | n/a | n/a | WorkCommand 42, 46, 47; Worker 443-445. `StopWorkerWhenIdleListener` is `--stop-when-empty` |
| Signals stop the `Worker` | messenger `Command/ConsumeMessagesCommand.php` | 322-347 | 358-383 | the command is the only place Symfony handles signals |
| Decode failure re-emitted by `encode()`, `HandledStamp` written by name | messenger `Transport/Serialization/Serializer.php` | `encode()` 152-153 (no failure envelope: `decode()` throws) | 174-206, 191-192 | 8.1 only for the failure envelope |
| Handler skipped when a `HandledStamp` names it | messenger `Middleware/HandleMessageMiddleware.php` | 58-59, 139-147 | 60-61, 141-149 | none |
| Schedule provider id `scheduler.provider.<name>` | scheduler `DependencyInjection/AddScheduleMessengerPass.php` | 110-122 | 119-131 | line shift only |
| `StopWorkerOnTimeLimitListener` | messenger `EventListener/StopWorkerOnTimeLimitListener.php` | 24-56 | 20, 26-60 | not used: the `time_limit` run option replaces it; deprecated on 8.1 |
| Limit listeners | messenger `EventListener/StopWorkerOnMessageLimitListener.php`, `StopWorkerOnMemoryLimitListener.php` | 27-49, 26-48 | 27-49, 26-48 | none |
| `ResetServicesListener` | messenger `EventListener/ResetServicesListener.php` | 16, 26-48 | 15, 29-56 | resetter interface moved to dependency-injection |
| `ServicesResetter`, `ResettableServicePass` | http-kernel `DependencyInjection/ServicesResetter.php`, `ResettableServicePass.php` (7.4); dependency-injection `ServicesResetter.php`, `Compiler/ResettableServicePass.php` (8.1) | 25-37, 24-61 | 23-36, 24-74 | http-kernel classes are deprecated aliases on 8.1 |
| Retry listener | messenger `EventListener/SendFailedMessageForRetryListener.php` | 47-82, 109-146 | 47-82, 109-146 | 8.1 honours `forceRetry` (119, 128) |
| Failure transport listener | messenger `EventListener/SendFailedMessageToFailureTransportListener.php` | 30-72, 95-100 | 30-72, 95-100 | constructor takes the name map on both |
| Error details listener | messenger `EventListener/AddErrorDetailsStampListener.php` | 20-35 | 20-35 | none |
| `MultiplierRetryStrategy` | messenger `Retry/MultiplierRetryStrategy.php` | 42-47, 69-90 | 42-47, 69-90 | none |
| Recoverable exception | messenger `Exception/RecoverableMessageHandlingException.php` | 19-30 | 19-43 | 8.1 adds `forceRetry` |
| Stamps in the allowed list | messenger `Stamp/DelayStamp.php`, `RedeliveryStamp.php`, `ErrorDetailsStamp.php`, `SentToFailureTransportStamp.php` | 22-27, 23-28, 23-28 (54), 21-26 | 24-29, 24-29, 23-28 (54), 21-26 | `exceptionCode` is `int\|string` on both |
| Serializer, non-sendable stamps, decode | messenger `Transport/Serialization/Serializer.php` | 92-114, 149 | 104-139, 188 | 8.1 returns a wrapped envelope instead of throwing |
| `DecodeFailedMessageMiddleware` | messenger `Middleware/DecodeFailedMessageMiddleware.php` | absent | 30-90 | 8.1 only |
| Receiver decode failure | doctrine-messenger `Transport/DoctrineReceiver.php` | 148-158 | 146-160 | 7.4 rejects and rethrows; 8.1 wraps |
| Receivers on decode failure (changelog) | messenger `CHANGELOG.md` | absent | 7-9, 18 | 8.1 only |
| `HandleMessageMiddleware`, `SendMessageMiddleware` | messenger `Middleware/HandleMessageMiddleware.php`, `SendMessageMiddleware.php` | 35-39, 32-70 (47) | 36-41, 33-73 (48) | 8.1 adds the clock argument |
| `RedispatchMessage`, handler | messenger `Message/RedispatchMessage.php`, `Handler/RedispatchMessageHandler.php` | 16-32, 26-28 | 16-32, 26-28 | none |
| `TransportFactoryInterface`, Doctrine factory, DSN options | messenger `Transport/TransportFactoryInterface.php`; doctrine-messenger `Transport/DoctrineTransportFactory.php`, `Transport/Connection.php` | 28-30; 28-60; 95 | 28-30; 29-67; 93 | none |
| `RecurringMessage` | scheduler `RecurringMessage.php` | 49-51, 57-71, 76 | 49-51, 57-71, 76 | none |
| `#[AsCronTask]`, `#[AsPeriodicTask]`, `#[AsSchedule]` | scheduler `Attribute/AsCronTask.php`, `AsPeriodicTask.php`, `AsSchedule.php` | 34-43, 35-45, 20-27 | 34-43, 35-45, 20-27 | none |
| Task autoconfiguration | framework-bundle `FrameworkExtension.php` | 858-880 | 775-797 | none |
| `AddScheduleMessengerPass` | scheduler `DependencyInjection/AddScheduleMessengerPass.php` | 48-54, 59-118, 113-118, 126-140 | 48-54, 59-127, 122-127, 135-149 | line shift only |
| Scheduler definitions | framework-bundle `Resources/config/scheduler.php` | 21-40 | 21-40 | none |
| `Schedule`, provider contract | scheduler `Schedule.php`, `ScheduleProviderInterface.php` | 44-48, 145-155; 16 | 44-48, 145-155; 16 | none |
| `schedule://` transport | scheduler `Messenger/SchedulerTransportFactory.php` | 34-54 | 34-54 | none |
| Cron trigger, hashed expression | scheduler `Trigger/CronExpressionTrigger.php` | 61-76 | 61-76 | none |
| Fixed interval check | scheduler `Trigger/PeriodicalTrigger.php` | 25-80 | 25-80 | none |
| Resource tags | dependency-injection `Definition.php` `addResourceTag()`; `ContainerBuilder.php` `findTaggedResourceIds()` | 465; 1398 | 472; 1402 | 8.1 declares the `$throwOnAbstract` parameter; 7.4 reads it with `func_get_arg()`, so the same call works on both |
| Attribute autoconfiguration | dependency-injection `ContainerBuilder.php` `registerAttributeForAutoconfiguration()` | 1491 | 1494 | none |

## Deliberate exceptions

| Exception | Reason |
|---|---|
| `CommandSerializer` instead of Symfony's `Serializer` or `PhpSerializer` as `messenger.default_serializer` | A queue row must not choose a class or carry an arbitrary stamp (Serialized-payload contract). The payload contract and the closed stamp list make the decoded envelope something the code already trusts. Symfony's `Serializer` instantiates the class named by the `type` header and every `X-Message-Stamp-*` class; `PhpSerializer` calls `unserialize()`. |
| `messenger.listener.stop_worker_on_restart_signal_listener` is not defined | It needs a cache pool shared by every worker of the component. The framework binds no shared pool (the cache pool is per composition), and `messenger:stop-workers` without one would be a command that does nothing. A component that wants it registers the listener over its pool. |
| A transport that is not synchronous with no failure transport fails the compile | FrameworkBundle accepts it, and the `Worker` then rejects an unrecoverable message and it is lost. A queue that loses messages silently is worse than a configuration error at boot, so `MessageRoutingPass` refuses it and names the transport. |
| `encode()` accepts the envelope that wraps a decode failure | The row cannot be decoded, but it must reach the failure transport. Its body is copied as a string and never decoded or instantiated, which is what Symfony's serializer does on 8.1. |
| `ErrorDetailsStamp` is written without its `FlattenException` | A trace in a queue row holds file paths and arguments. The class, the code and the reference are enough for `messenger:failed:show`. |
| `ErrorDetailsStamp` carries a fixed message with a reference, not the text of the exception (amendment of 2026-12-22) | Symfony writes the text. A handler does not choose what a provider or a driver puts in its exception, and a queue row is read by more people, and kept for longer, than a log. The class and the code stay in the row; the text, the previous exceptions and the trace go to the log under the reference, with the known secrets removed and no argument values. Only the last `ErrorDetailsStamp` is written, so the text of an older row does not travel to a new one. A row that cannot be decoded is outside this: Symfony's `messenger:failed:show` can print the error it meets while it reads the row, which is not stored (8.1 with `-vv`; 7.4 always, and its Doctrine transport removes the row). |
| The loggers of Symfony's retry and failure listeners are wrapped (amendment of 2026-12-22) | They log the raw text and the exception, whose raw text a formatter prints. The text loses its known secrets, and the exception is dropped because `FailureDetailsListener` has just logged it. |
| `CommandInterface` is required, but only on a message routed to a transport that uses `CommandSerializer` | Symfony accepts any message. A sync-only message stays a plain object. The requirement follows the serializer, so it is a compile-time failure for routed messages and an encode-time failure for dynamic routes. |
| `MessageRoutingPass` fails at compile time | Symfony fails at the first dispatch, on a transport name it cannot find. Failing at boot is the same rule, earlier. |
| The default waits are 30 seconds, 2 and 10 minutes (amendment of 2026-12-28) | Symfony's are 1, 2 and 4 seconds, so a system that is down for a minute spends every attempt. The three do not come from one multiplier, so the default is a strategy with a list. |
| `StopWorkerWhenIdleListener` | Symfony has no stop on an empty queue. The listener uses the official extension point (`WorkerRunningEvent::isWorkerIdle()`) and nothing else. Laravel's `--stop-when-empty` is the same behaviour. |
| `WorkerFactory` | Symfony builds its `Worker` inside the console command, which a host tick cannot call. The factory builds the same `Worker` with the same listeners and adds nothing to its behaviour. |
| The Doctrine transport's keepalive is not wired for a host tick, and `redeliver_timeout` keeps Symfony's limit | `WorkerFactory` arms no `SIGALRM` keepalive, because a host tick cannot own the process signals; `messenger:consume` has it (A long work keeps its message by itself). Without it, a message whose handler runs longer than `redeliver_timeout` (3600 s by default, a DSN option) goes to another worker, which counts a failed attempt and sends the message again (Retry). A handler that always runs longer therefore spends its retries, and the message ends in the failure transport although each run may have done its work. A handler that runs for long asks for more time (Time of one delivery), or the plugin raises `redeliver_timeout` above its longest handler. |
| A new `Worker` per tick, with per-run listeners added to and removed from the shared dispatcher | `Worker::stop()` is final for that instance, and limit listeners count. Reuse would carry a stopped flag and a counter into the next tick. Symfony's console command adds them once because its process ends. |
| Signal handlers only when `WorkerRunOptions::$signals` is not empty | Symfony installs them only in the console command, which a host cannot call. A host tick must not install handlers, so the default is empty; a long-running host worker asks for them and gets the same `stop()` call the command makes. |
| `#[RecurringCommand]` instead of `#[AsCronTask]` for commands | `#[AsCronTask]` calls a service through `ServiceCallMessage`: it does not build a command, and middleware sees the call, not the command. Symfony has no attribute that dispatches a command object. `RecurringMessage::cron()` and `every()` do the scheduling; only the declaration is ours. `#[AsCronTask]` and `#[AsPeriodicTask]` stay available for service calls. |
| `#[AsCronTask]` and `#[AsPeriodicTask]` are refused in a host, and `transports` on them is refused with `CommandSerializer` | A host has no scheduler process, so the tag would never fire; the adapter fails at boot instead of dropping it. The serializer accepts only a command, and these attributes send a service call. |
| `RecurringCommandPass` decorates a component's own provider of the same name | `AddScheduleMessengerPass` refuses two providers for one name. Decorating keeps the component's `#[AsSchedule]` class. |
| `RecurringCommandCatalog` and `RecurringCommandDeclaration` | Symfony has no read API for the schedule of a host that does not run the scheduler. Moodle and WordPress project the catalog into their own task systems. |
| Host tasks run a `Worker` per envelope and never rethrow, except when the retry or failure send fails | A rethrow lets the host retry on top of Symfony's retry, so the task rethrows only when the retry or failure transport cannot be written. Then the original is neither acked nor rejected, as in Symfony's Worker, and the host's retry of that task redelivers it, logged at critical level. No message is lost. |
| A lost delivery of `doctrine://` is a failed attempt (amendment of 2026-12-24) | Symfony's Doctrine transport hands the message to its handler again, so one that brings the worker down comes back for ever, whatever `max_retries` says. Symfony has the answer for AMQP, `RejectRedeliveredMessageMiddleware`, whose purpose is to end that loop through the retry logic. The framework's middleware does the same for a row whose `delivered_at` was already set. It differs in one point: the worker rejects an AMQP message before it sends the retry, and here the row stays until the retry is sent, so a failure between the two loses nothing. |
| Only the worker that holds a `doctrine://` message finishes it (amendment of 2026-12-24) | The bridge removes a row by its id. A worker that took longer than `redeliver_timeout`, and whose message went to another worker, removed the row the other one was handling, and the message was lost if that one stopped. `ClaimingDoctrineTransport` (`@internal`, a subclass of the bridge's transport) keeps the `delivered_at` of each delivery and asks for it when it acknowledges, rejects or keeps alive, so a delivery that was lost changes nothing. It also sends no retry and no copy to a `doctrine://` failure transport for it: the worker that holds the message decides. Nothing new is stored: `delivered_at` is the bridge's column. |
| `DoctrineTransportFactory` takes the container's DBAL connection | A standalone host has one database connection, shared with the domain tables. The bridge's own factory needs a `Doctrine\Persistence\ConnectionRegistry`, and `doctrine/persistence` is only a dev requirement of the bridge (`composer.json:25` on 7.4, `:27` on 8.1). |
| `ProfilingMiddleware` | `TraceableMiddleware` needs the Stopwatch and records into the debug toolbar, not into `ProfileCollectorInterface`. |
| A user-context middleware in the default stack, right before `dispatch_after_current_bus`, and its frame half right after it, when a resolver is bound | Symfony has no user context on the bus. The middleware only adds a stamp that Symfony ignores. It sits before `dispatch_after_current_bus` because the context of a nested dispatch is the one at the moment of the dispatch, and its frame half after it because a deferred envelope is handled after the first half has returned. Without a resolver (or with the null one) the stack is FrameworkBundle's. |
| Definitions are plain code (`MessengerOptions`), not a config tree | The framework has no `Configuration` tree or bundle. The ids and the behaviour are FrameworkBundle's. |
| No amqp, redis, sqs, beanstalkd, signing, deduplication or `traceable` definitions | Each needs a package or a service the framework does not require. A component that installs a bridge gets its factory tagged by autoconfiguration. |
| Bounded retry of a recoverable exception differs by line | `RecoverableMessageHandlingException` ignores `max_retries` on 7.4 and by default on 8.1. The framework does not wrap it: Symfony's name keeps Symfony's behaviour, also for its `retryDelay`, which takes the place of the wait of the transport when it is shorter (limit, 2026-12-29), and a handler on 8.1 passes `forceRetry: false` when it needs a bound. |

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| `#[AsMessageHandler]` cases of Symfony's `HandlersLocatorTest` and `MessengerPassTest` (7.4 and 8.1), sync and async dispatch over `InMemoryTransport` and the Doctrine transport | tests/Bus/AsMessageHandlerParityTest | coded |
| Autoconfiguration tags (handler, batch handler, transport factory, message on both lines with `transports`, command, schedule, tasks), all present after `MessengerDefinitions::register()` alone | tests/Bus/MessengerAutoconfigurationTest | coded |
| Default stack and service ids equal the installed FrameworkBundle `messenger.php` and default middleware list; `MessageBusFactory` builds the same stack; both with `RejectLostDeliveryMiddleware` in the container as the one difference | tests/Bus/MessengerDefinitionsParityTest | coded |
| Handler private, handler locator is the only reader, missing handler throws on sync and fails in the worker | tests/Bus/HandlerResolutionTest | coded |
| The two seams: declared transport options reach the factory unchanged with `transport_name`; a decorator of `messenger.transport_factory` sees every creation for transports of several factories in one container, and may change the DSN and options before the chain chooses a factory | tests/Bus/MessengerSeamsContractTest | coded |
| Routing by `#[AsMessage(transport:)]`, repeated attribute, `MessengerOptions::$routing`, unrouted message is sync | tests/Bus/MessageRoutingTest | coded |
| Compile fails for an unknown transport, for a routed message that is not a `CommandInterface`, for a non-synchronous transport without a failure transport, and for `scheduler.task` `transports` on a `CommandSerializer` transport | tests/Bus/MessageRoutingPassTest | coded |
| `DispatchAfterCurrentBusMiddleware` order in the default stack | tests/Bus/DispatchAfterCurrentBusTest | coded |
| Worker stops on message limit, on time limit (7.4 and 8.1 jobs), on memory limit, and when idle; `max_retries=5` gives five redeliveries, then the failure transport; unrecoverable exception is not retried; a `ResetInterface` service is reset between messages | tests/Bus/Worker/WorkerFactoryTest | coded |
| Idle listener stops on `isWorkerIdle()` and skips the sleep | tests/Bus/Worker/StopWorkerWhenIdleListenerTest | coded |
| A new `Worker` per call; per-run listeners are removed after the run, also when it throws; counters do not carry over | tests/Bus/Worker/WorkerFactoryIsolationTest | coded |
| `time_limit` run option, always passed (7.4.10 floor) | tests/Bus/Worker/WorkerTimeLimitTest | coded |
| `StopWorkerOnCustomStopExceptionListener` and `ResetMemoryUsageListener` under FrameworkBundle's ids, and per run in the factory; a stop in one run does not stop the next | tests/Bus/Worker/WorkerOfficialListenersTest | coded |
| What is repeated and fails stays in the failure transport, for any failure and any number of times, and comes back within 36 seconds | tests/Bus/Worker/RepeatedFailureTest; the clause of `DurableFailureTransportConformanceTestCase` | coded |
| A run by hand takes the turn of the schedule, says who asked, and needs the id of one declaration when the class has more | tests/Bus/Console/RunRecurringCommandTest, `RecurringTurnConformanceTestCase` | coded |
| Under the real worker, in symfony/messenger 7.4 and 8: the turn lasts until the work ends, also when it fails or the worker stops with an error; it comes back after the death of a process; a long run keeps it; and a worker that stops loses none of the other tasks that are due (amendment of 2026-12-29) | tests/Bus/Transport/ScheduleTurnOnTheWorkerTest | coded |
| The last attempt, when it is lost, says for each message that the work may have run (amendment of 2026-12-29) | tests/Bus/Worker/DeliveryOfEachTypeTest | coded |
| With no host: one run at a time with two processes, one run after the time lost, no run in line, and no start without `ScheduleOptions` | tests/Bus/Transport/ScheduleTransportTest, tests/Runtime/StandaloneScheduleTest | coded |
| A run that goes to a queue: the next one waits for its end with two workers, a worker that dies, work tried for days, the last failure, a lost message, a late delivery and a sending that fails | tests/Bus/Schedule/QueuedTurnsTest, tests/Runtime/StandaloneScheduleTest, `RecurringTurnStoreConformanceTestCase` | coded |
| A time with no zone is in the zone of the application or in UTC, also for `#[AsCronTask]`; with no parameter the catalog has `null` | tests/Bus/RecurringCommandPassTest, tests/Runtime/StandaloneConsoleTest | coded |
| The hour of a place on the days when its clock changes | tests/Bus/PlaceHourTriggerTest | coded |
| A transport that names no wait uses 30 s, 2 min and 10 min with a random part; one that names a wait has Symfony's strategy and defaults | tests/Bus/RetryDefaultsTest | coded |
| `WorkerRunOptions::$signals`: a signal stops the run, the previous handlers are restored after the run, also when it throws, an empty list installs none, a non-empty list without `pcntl` throws | tests/Bus/Worker/WorkerSignalsTest | coded |
| `messenger.bus.default` carries `middag.host_entry`, the alias does not, and a host reads the bus by that id | tests/Bus/MessengerHostEntryTest | coded |
| Allowed stamps round trip (`handled` with the name only), `int\|string` ids and codes keep their type, `ErrorDetailsStamp` carries no trace | tests/Bus/CommandSerializerStampsTest | coded |
| A handler that fails twice is retried on a serialized transport with `DelayStamp` and `RedeliveryStamp` kept, then reaches the failure transport with `ErrorDetailsStamp`; a stamp outside the list stays refused; an undecodable row (8.1) reaches the failure transport with its original body and `type`; a message with two handlers whose second fails does not run the first again | tests/Bus/SerializedRetryTest | coded |
| The text of an exception, of its previous ones and of its trace reaches no queue row, and `messenger:failed:show` does not print it for a message it can decode; the last failure replaces the ones of an older row; the row and the log share one reference per message, kept through the retries; the log has the text with the known secrets removed | tests/Bus/SerializedRetryTest (`theTextOfAnExceptionStaysInTheLogWithItsSecretsRemoved`), tests/Bus/Worker/FailureDetailsListenerTest, tests/Logging/SecretTextRedactorTest | coded |
| Payload round trip, rejected envelopes, non-command message, stamps outside the list not written or read, FQCN stamp key ignored, every decode failure is `MessageDecodingFailedException` | tests/Bus/CommandSerializerTest | coded |
| Message class outside the contract, or a stamp outside the list, is refused (Serialized-payload contract) | tests/Bus/CommandSerializerSecurityTest | coded |
| `ProfilingMiddleware` records the class and the duration, also when the handler throws | tests/Bus/ProfilingMiddlewareTest | coded |
| The user-context rules: a send carries the resolver's user (a string id keeps its type, an anonymous request an explicit `null`); an explicit stamp, id or `null`, wins and the resolver is not asked; a message no sender takes is not stamped and the resolver is not asked; `TransportNamesStamp` counts as sending; a received envelope is never stamped; a dispatch while handling a received envelope inherits its user, `null` or no stamp giving `null`, also when deferred by `DispatchAfterCurrentBusStamp` and through a nested synchronous handling; an explicit stamp on a synchronous dispatch opens a frame its nested dispatch inherits; an exception of the resolver sends nothing; the frame is closed after a handler throws; an in-process dispatch held by `DispatchAfterCurrentBusStamp` runs in its own explicit stamp (`null` in a user's request, another user in a received handling) and an unstamped one keeps the frame of its dispatcher; a resolver given as a closure is built only when a send asks it; the factory adds the two halves only with a resolver and senders | tests/Bus/Middleware/UserContextMiddlewareTest | coded |
| The pass puts the middleware right before `dispatch_after_current_bus` when a resolver is bound, after profiling; without a resolver, or with the null one, the compile passes and the stack is FrameworkBundle's; the factory builds the same stack as the container; a dispatch on another bus while a received envelope is handled inherits (one frame per process); a batch handler's flush runs in the frame of the item that filled the batch, so its unstamped follow-ups take that item's user and stamped ones keep each item's | tests/Bus/DependencyInjection/UserContextMiddlewarePassTest | coded |
| Retries and the failure transport keep the user of the first dispatch, one stamp only, and the resolver is asked once; `messenger:failed:retry` handles as the original user and the handler's follow-up inherits it | tests/Bus/SerializedRetryTest (`theRetriesAndTheFailureTransportKeepTheUserOfTheFirstDispatch`, `failedRetryHandlesAsTheOriginalUserAndItsFollowUpInheritsIt`) | coded |
| A scheduler redispatch and a dispatch of a command run by `middag:recurring:run` carry `null`, while the process resolver has a user | tests/Bus/RecurringCommandTest (`aScheduledRedispatchIsSentWithNoUserEvenWhenTheProcessHasOne`), tests/Bus/Console/RunRecurringCommandTest (`aDispatchOfTheRecurringCommandsHandlerCarriesNoUserEvenWhenTheProcessHasOne`) | coded |
| Standalone: a message sent during a request while a user is authenticated carries the id, with nobody authenticated `null`; with no request (a CLI, a worker, in `dev` with the native session) the send carries `null` and the session is not built; a received envelope never builds the resolver; without an authenticator nothing is stamped; a resolver bound by a module's `build()` stamps the bus | tests/Runtime/StandaloneUserContextTest | coded |
| `SessionAuthenticator` with a request stack never starts a session to answer `id()` or `user()`: no request or no session cookie gives `null`; the cookie of the session, or a started session, is read; a storage error of an existing session propagates | tests/Http/Auth/SessionAuthenticatorNoStartTest | coded |
| The profiling middleware is on the bus only when a collector is bound, also by a module; without one the compile passes | tests/Runtime/StandaloneProfilingTest, tests/Bus/MessengerDefinitionsParityTest (`theProfilingMiddlewareIsFirstWhenACollectorIsBound`) | coded |
| A message that stops its worker each time runs `max_retries + 1` times and ends in the failure transport as a `LostDeliveryException`; one whose worker stopped once is handled by the next; a message of the failure transport stays there however often its worker stops | tests/Bus/Worker/LostDeliveryTest | coded |
| A type that holds waits in the failure transport after a lost delivery; the total time counts from the first dispatch, through the retries, and not from a delay that the sender asked for; an old message counts from its first reading; a type that declares nothing is named once in the log | tests/Bus/Worker/DeliveryOfEachTypeTest | coded |
| A handler keeps its message for the time it asks for, also beyond `redeliver_timeout`, and a shorter request takes nothing away; with no such limit, or outside a worker, the call does nothing | tests/Bus/Worker/WorkerDeliveryTimeTest; tests/Bus/Transport/DeliveryClaimTest; tests/Database/Matrix/QueueClaimMatrixTest | coded |
| Work longer than a minute keeps its message, with the real signal; the alarm ends with the message and with the total time of the type | `tests/Bus/Console/ConsumeKeepAliveTest`; `tests/Database/Matrix/QueueClaimMatrixTest` | coded |
| A worker that lost its `doctrine://` message to another one does not remove it, does not extend it and sends no copy of it; the worker that holds it finishes it, also after a keepalive; a message read by its id is removed | tests/Bus/Transport/DeliveryClaimTest on SQLite; tests/Database/Matrix/QueueClaimMatrixTest on PostgreSQL, MySQL and MariaDB | coded |
| `doctrine://` DSN built over the shared DBAL connection, tagged only when the packages exist | tests/Bus/Transport/DoctrineTransportFactoryTest (case `tagsTheFactoryOnlyWhenThePackagesExist`) | coded |
| Host receiver drains and exits, retries and uses the failure transport (a `ListableReceiverInterface` registered under the alias the run uses), rejects a poison row | tests/Conformance/HostReceiverDefaultsTest | coded |
| Host task never rethrows, except when the retry or failure send fails, where the original stays unacknowledged and is redelivered: unrecoverable goes to the failure transport, recoverable is resent with `DelayStamp` and `RedeliveryStamp`, a failing retry or failure send is not acked, rethrown and redelivered | tests/Conformance/HostTaskFailureSemanticsDefaultsTest | coded |
| A host boot that fails before the Worker runs is the second rethrow case: the task rethrows, writes one `critical` line through the fallback logger with the task id and the exception class, and does not touch the failure transport | tests/Conformance/HostTaskFailureSemanticsDefaultsTest (`aBootFailureRethrowsAndLogsCritical`) | coded |
| Cron form dispatches the command at 03:00 on a `MockClock`; frequency form dispatches every hour; the catalog tells them apart | tests/Bus/RecurringCommandTest | coded |
| Constructor validation, named arguments, missing required argument, invalid cron, decoration of an existing provider, provider id `middag.recurring_commands.<name>`, `#[RecurringCommand]` and `#[AsCronTask]` in one schedule | tests/Bus/RecurringCommandPassTest | coded |
| A middleware id that an adapter inserts into `messenger.bus.default.middleware` before `MessengerPass` runs joins the default bus stack between `failed_message_processing_middleware` and `send_message` | tests/Bus/MessengerConfiguratorTest (`anAdapterMiddlewareInsertedBeforeMessengerPassJoinsTheStack`) | coded |
| Catalog read API, `createCommand()`, `frequencySeconds()` for fixed and calendar intervals, `hasCron()` | tests/Bus/RecurringCommandCatalogTest | coded |
| `#[AsCronTask]` and `#[AsPeriodicTask]` run a service call through `AddScheduleMessengerPass`; `transports` on a `CommandSerializer` transport fails the compile; a host adapter fails at boot on a `scheduler.task` tag | tests/Bus/AsCronTaskTest | coded |
| Services reset between messages with the resetter of the installed line | tests/Bus/ServicesResetterWiringTest | coded |
| None of the types in "Not in the framework" exists | tests/Architecture/NoShadowBusTypesTest | coded |
| `symfony/scheduler`, `dragonmantank/cron-expression` and `symfony/console` are in `require`; `suggest` names no worker, schedule runner or cron engine of the framework | tests/Tooling/ComposerBusRequirementsTest | coded |
| Symfony's `messenger:consume`, `messenger:failed:show\|retry\|remove` and `debug:scheduler` are services tagged `console.command` in the compiled container, with the failure transport named on the failed commands | tests/Bus/Console/MessengerConsoleCommandsTest | coded |
| `messenger:consume --stop-when-empty` drains and returns and leaves no listener; `middag:recurring:run` builds the command with its arguments, dispatches it as received, takes a unique short name and refuses an unknown or ambiguous one; the standalone console has both; the compile-time readers answer in an adapter pass after the recurring pass and are empty before it | `tests/Bus/Console/ConsumeMessagesCommandTest`, `tests/Bus/Console/RunRecurringCommandTest`, `tests/Runtime/StandaloneTransportsTest` (`theConsoleHasTheDrainingConsumeAndTheRecurringRun`), `tests/Bus/DependencyInjection/CompileTimeReadersTest` | coded |

## Consumer impact

**All hosts (user context).** A message sent while a user acts now carries that user's id where it used to carry no stamp, so where the host applies the stamp it runs as the user who asked for it. The host reads `null` and no stamp as no user, never as the cron or administrator user. Code that asks `UserContextResolverInterface::getCurrentUserId()` outside the bus handles its two other answers: `null` for work no user asked for (a CLI command, a cron or scheduler run), even while the process holds an authenticated user, and an exception an adapter throws to refuse the work, which propagates. The user-context kit proves the `null` with `actAsSystemWork()` (FW-024).

**middag-io/moodle**
- Provides the host transport over `adhoc_task` as a Symfony `TransportInterface` and registers it as `messenger.transport.<name>`; `send()` maps `DelayStamp` to the next run time.
- Provides the task base. It runs `WorkerFactory::run()` over a one-envelope receiver, never rethrows, except when the retry or failure send fails, where the original stays unacknowledged and is redelivered, or when the host boot fails, and extends `HostTaskFailureSemanticsConformanceTestCase` and `HostReceiverConformanceTestCase`.
- Maps each `#[RecurringCommand]` attribute to the task row that the plugin's hand-written `db/tasks.php` returns. The row is read from the attribute of the task's command class by reflection, with no container and no boot, because Moodle includes that file during install and upgrade. No `db/*.php` file is generated, a declaration it cannot express throws when the row is built, and each task dispatches the command its attribute declares on the bus. The rows are checked against `RecurringCommandCatalog` at compile time. It throws at boot when the container holds a `scheduler.task` tag.
- Provides a durable failure transport (`ListableReceiverInterface`) and names it in `MessengerOptions::$failureTransport`.
- Calls `MessengerDefinitions::register()` (which calls `MessengerAutoconfiguration::register()`), `MessengerConfigurator::configure()` and `KernelPasses::register()` on the builder it already owns. The Moodle database transport is not used: the host refuses `doctrine://`.
- Uses `MessageBusInterface` from Symfony in its type hints.

**middag-io/wordpress**
- Provides the host transport over Action Scheduler (WP-Cron as fallback for single actions) and the same task base and conformance tests. `send()` maps `DelayStamp` to `as_schedule_single_action()`.
- Projects `RecurrenceKind::Frequency` to WP-Cron intervals and `RecurrenceKind::Cron` to Action Scheduler. At boot, when `RecurringCommandCatalog::hasCron()` is true and Action Scheduler is absent, it throws with the command class and the package name.
- Each plugin that owns a kernel registers its own definitions on its own builder.
- It throws at boot when the container holds a `scheduler.task` tag, and registers a durable failure transport the same way Moodle does.

**demo**
- The shared `domain/` declares handlers with `#[AsMessageHandler]`, routing with `#[AsMessage(transport:)]` and schedules with `#[RecurringCommand]`. None of them needs a host class, so the same domain runs on the standalone, Moodle and WordPress shells.
- The standalone shell consumes with the console commands of FW-025 and runs the queue and the scheduled task in its end-to-end suite.

**boilerplates**
- The Moodle and WordPress boilerplates call the three registration entry points (`MessengerDefinitions::register()`, `MessengerConfigurator::configure()`, `KernelPasses::register()`) and ship a worked example: a handler, a routed message with `serialized-payload` methods, and a `#[RecurringCommand]` with a cron expression and one with a frequency.
- The WordPress boilerplate documents the Action Scheduler requirement for cron expressions.
- Neither boilerplate keeps a command-worker, a schedule-runner or a `#[Schedule]` attribute.
