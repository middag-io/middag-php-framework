---
title: 'HTTP kernel on Symfony HttpKernel with kernel.* events; PSR-15 as an optional edge'
status: accepted
date: 2026-05-20
last-updated: 2026-12-29
lang: en
domains: [framework, http]
deciders: [leadership]
decision: 'The kernel is Symfony HttpKernel assembled by the framework factory; own behaviour is listeners and value resolvers; the order is access gate, route middleware, then arguments; #[Middleware] has two phases over events; PSR-15 is an optional edge class; hosts enter and emit through HttpFoundation.'
related: [FW-002, FW-006, FW-007, FW-010, FW-012, FW-014, FW-015, FW-016, FW-019, FW-020, FW-021, FW-022, FW-024, FW-025]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/psr15-bridge-and-middleware.md]
---

# FW-001: HTTP kernel on Symfony HttpKernel with kernel.* events; PSR-15 as an optional edge

## Context

Every component on the framework (standalone runtime, Moodle plugin, WordPress plugin) turns a request into a response through one kernel. The kernel has five jobs: match the route, decide access, run per-route middleware, resolve action arguments, and finish the response.

Symfony's `HttpKernel` already does these jobs, with a documented event order and attributes that act through its events. Dispatch code of the framework's own would copy it, and a copy has costs:

- **Name clash.** A framework class that has the short name of Symfony's `HttpKernel` or `HttpKernelInterface` with another contract (PSR-7 in, PSR-7 out) misleads every reader who knows Symfony.
- **Silent gaps.** `#[MapRequestPayload]`, `#[MapQueryString]` and `#[MapUploadedFile]` act through `kernel.controller_arguments`, and `#[WithHttpStatus]` and `#[WithLogLevel]` act on `kernel.exception`. A kernel that dispatches neither event refuses the first group with a `LogicException` and ignores the second. `#[Cache]` would be partial: `etag`, `lastModified` and `if` refused.
- **Several argument chains.** Each kernel (the shared one, the WordPress REST one) and each route closure would resolve arguments by its own chain, and none would be Symfony's `ValueResolverInterface`.
- **Aging.** Each Symfony minor can change the semantics that were copied. `#[Cache]` already runs on other events and priorities in 8.x than in 7.4 (see `#[Cache]`).
- **PSR-7 round trips.** A kernel typed on PSR-7 makes the host build a PSR-7 request from globals only to convert it back. A PSR-7 response cannot stream, so `StreamedResponse` and `BinaryFileResponse` would be buffered.
- **Access guarantee.** Route middleware must run before arguments are resolved. If it does not, an uncoercible route value answers 404, a DTO answers field errors and services are built for a caller the middleware would refuse. Any change of kernel must keep this order.
- **Standalone protection.** A standalone runtime that keeps sessions, flash and CSRF in a PSR-15 pipeline in front of the kernel would lose all three when the kernel is replaced by one that has no equivalent.

The supported Symfony range is 7.4 to 8.x. Where 7.4 and 8.1 differ, this record says so.

## Decision

### Core: Symfony HttpKernel with `kernel.*` events

- The kernel is `Symfony\Component\HttpKernel\HttpKernel`. The framework does not subclass it and does not ship a class named `HttpKernel` or `HttpKernelInterface`. Consumers type against `Symfony\Component\HttpKernel\HttpKernelInterface`. No framework class shares a short name with a class of the HttpKernel component: the static lifecycle contract of a host kernel is `Middag\Framework\Kernel\Contract\HostKernelInterface` (FW-016), not a second `KernelInterface`.
- `Middag\Framework\Http\HttpKernelFactory::register(ContainerBuilder $container): void` registers the kernel services. It mirrors FrameworkBundle's wiring and reads the `kernel.debug` parameter:

  | Service id | Class | Notes |
  |---|---|---|
  | `http_kernel` | `HttpKernel` | public through tag `middag.host_entry` (FW-022); alias `HttpKernelInterface`; constructed with `handleAllThrowables: true` |
  | `request_stack` | `RequestStack` | alias `RequestStack` |
  | `controller_resolver` | `Middag\Framework\Http\Controller\LocatorControllerResolver` | see Controller resolution |
  | `argument_metadata_factory`, `argument_resolver` | `ArgumentMetadataFactory`, `ArgumentResolver` | registered by `HttpKernelFactory::register()` (through `ArgumentResolverDefinitions`), which `KernelPasses::register()` calls once, because the kernel needs the event dispatcher and the compiler passes that `KernelPasses` owns; the resolver list, its tags and its priorities (Symfony's plus the framework's own) are fixed by FW-019, and `ControllerArgumentValueResolverPass` builds it. `http_kernel` takes the `argument_resolver` service |
  | `router_listener` | `RouterListener` | matcher is the framework `RedirectingUrlMatcher`; `RequestContext` shared with the URL generator |
  | `exception_listener` | `ErrorListener` | `controller: null`, so it maps status and logs but renders nothing (FW-010) |
  | `response_listener` | `ResponseListener` | calls `Response::prepare()` |
  | `locale_listener` | `LocaleListener` | the route's `_locale` reaches `Request::setLocale()`; the default locale and the router are constructor arguments; it is tagged as a subscriber |
  | `controller.cache_attribute_listener` | `CacheAttributeListener` | see `#[Cache]` |
  | `kernel.controller_attributes_listener` | `ControllerAttributesListener` | registered only when the class exists (8.x), with `ControllerAttributesListenerPass` |

- `KernelPasses::register()` (FW-022) adds the passes this needs: `Middag\Framework\Kernel\Container\ControllerLocatorPass` (`TYPE_BEFORE_OPTIMIZATION`; it builds the locator `middag.controller_locator` of every service tagged `controller.service_arguments`, which `LocatorControllerResolver` reads), `RegisterControllerArgumentLocatorsPass` and `ControllerArgumentValueResolverPass` (both `TYPE_BEFORE_OPTIMIZATION`, FW-019), `RemoveEmptyControllerArgumentLocatorsPass` (`TYPE_BEFORE_REMOVING`) and, on 8.x, `ControllerAttributesListenerPass` (`TYPE_BEFORE_REMOVING`). The same call adds `AccessConfigurationPass` (priority 0, FW-020), `ReservedListenerPriorityPass` (below), and `MessageRoutingPass` and `RecurringCommandPass` (FW-008). The event registrar of FW-007 adds `AddEventAliasesPass` and `RegisterListenersPass`.
- The factory calls `class_exists(ControllerAttributesListener::class)` with autoload on, before the compile. `CacheAttributeListener::getSubscribedEvents()` tests the same class with autoload off. Without the early call it would subscribe to the 7.4 events on an 8.x install. The listener set is fixed at compile time and is the same in the dumped container.
- `RequestExceptionInterface` becomes 400. `HttpKernel::handle()` wraps it in `BadRequestHttpException` before the `$catch` test, so it holds with `catch: false` too. The framework adds no `catch (Throwable)` of its own. Invalid host, malformed JSON body, invalid method override and the controller-not-allowed error are all 400 this way. The framework's own request exceptions implement the interface.
- `handleAllThrowables: true`. A `\Error` in a controller goes through `kernel.exception` and renders as a 500 envelope. With Symfony's default (`false`) it would escape the kernel in both 7.4 and 8.1.
- The request type is honoured. A sub-request runs the same listeners as a main request. The access gate and the route middleware never skip on `$type`.
- `HttpKernel::terminate($request, $response)` dispatches `kernel.terminate`. Every serving entry point calls it after the response is emitted (see Host entry and emission); a sub-request never does.
- No class under `src/` calls `Request::createFromGlobals()`. The entry point builds the request once. A controller receives it from the kernel.

### Event map

Listeners that are not Symfony's carry framework names. A higher number runs first.

| Event | Priority | Listener | Job |
|---|---|---|---|
| `kernel.request` | 1024 | `Middag\Framework\Http\EventListener\RequestIdListener::begin` (amendment of 2026-12-28) | main request only: gives the request an id of ours (`Middag\Framework\Observability\RequestId`). The id that arrives in `X-Request-Id` is ignored, unless the caller is on the list `middag.request_id.trusted_callers`; then it is kept beside ours |
| `kernel.request` | 384 | `Middag\Framework\Http\Inertia\InertiaRequestListener` (FW-016) | every composition that renders Inertia pages (the standalone one with its `inertia` option, FW-025), main request only (on a host, the serving plugin's), from the `InertiaConfiguration` service: resets the Inertia configuration, flushes the shared props, binds the request stack and writes the plugin's configuration and the props of its `SharedPropsProviderInterface` services, before any listener that can answer |
| `kernel.request` | 256 | `ValidateRequestListener` (FW-025) | trusted hosts and trusted proxies |
| `kernel.request` | 252 | `Middag\Framework\Http\EventListener\RateLimitListener` (FW-025) | throttling before CORS, session, router and access |
| `kernel.request` | 251 | `Middag\Framework\Http\Inertia\InertiaRequestListener::onSharedProps` (FW-025) | the standalone composition with its `inertia` option only: the props of the `SharedPropsProviderInterface` services, after the limit of requests, so a refused request runs none; there the listener at 384 writes the settings alone, and an error page built with Inertia still has them. A host has no limit here and does both steps at 384 (amendment of 2026-12-28) |
| `kernel.request` | 250 | `Middag\Framework\Http\EventListener\CorsListener::onRequest` | answers a CORS preflight with the route's `#[Cors]` policy, before authentication |
| `kernel.request` | 128 | `Middag\Framework\Http\Session\RequestSessionListener` (FW-021) | starts the session before anything reads it |
| `kernel.request` | 120 | `Middag\Framework\Http\Session\FlashShareListener` (FW-021) | shares flash messages |
| `kernel.request` | 100 | `LocaleListener::setDefaultLocale` | Symfony's, default locale on the request and the router context |
| `kernel.request` | 32 | `RouterListener` | match, `_route`, `_controller`, 404, 405 with `Allow` |
| `kernel.request` | 16 | `LocaleListener::onKernelRequest` | Symfony's, after the router so `_locale` is known |
| `kernel.controller` | 20000 | `Middag\Framework\Http\EventListener\InertiaResponseListener::keepAction` | notes the action that the route has, on an Inertia visit that writes, before the gate or anybody else changes it |
| `kernel.controller` | 128 | `RouteAccessListener` (FW-020) | the gate: login, capability, CSRF |
| `kernel.controller` | 127 | `ActingUser` (FW-015, amendment of 2026-12-28) | tells the log who acts, when the framework owns the session |
| `kernel.controller` | 118 | `CsrfTokenShareListener` (FW-021, FW-025) | shares the token after the gate accepted |
| `kernel.controller` | 64 | `Middag\Framework\Http\EventListener\RouteMiddlewareListener::before` | route middleware, first phase |
| `kernel.controller` | 40 | `Middag\Framework\Http\EventListener\ControllerLifecycleListener` | `setRequest()` for a request handler that did not get it at 96; the generic controller base answers with its `initializeRequest()` hook (FW-022) |
| `kernel.controller` | 63 and below | adapter listeners | extension point; Moodle's listener calls `preHandle()` of its own `MoodleControllerInterface` here, after the gate |
| `kernel.controller` | -10000 | `ControllerAttributesListener` (8.x) | dispatches per-attribute events |
| `kernel.controller_arguments` | 10 (7.4 `#[Cache]`) | `CacheAttributeListener::onKernelControllerArguments` | 304 before the payload is validated |
| `kernel.controller_arguments` | -10000 (8.x) | `ControllerAttributesListener::beforeController` | dispatches the attribute events; `#[Cache]` computes its 304 here |
| `kernel.controller_arguments` | 0 in 7.4, -10100 in 8.1 | `RequestPayloadValueResolver` | deserializes and validates `#[Map*]` (FW-019) |
| `kernel.view` | 8 | `Middag\Framework\Http\Inertia\InertiaRequestListener::onView` (FW-016) | builds the Inertia page from an `InertiaResponse`, only for the request this kernel's listener recorded at 384; any other request throws `LogicException` |
| `kernel.view` | 0 | `Middag\Framework\Http\EventListener\ControllerResultListener` | array, `JsonSerializable` and plain objects become JSON; a PSR-7 response becomes the response, with its status |
| `kernel.response` | 20000 | `Middag\Framework\Http\EventListener\InertiaResponseListener::keepAnswer` | notes what the action answered |
| `kernel.response` | 10000 (8.x) | `ControllerAttributesListener::afterController` | dispatches the attribute events in reverse order; `#[Cache]` applies its headers here |
| `kernel.response` | 1024, -256 | `Middag\Framework\Http\EventListener\RequestIdListener::answer`, `::answerAgain` (amendment of 2026-12-28) | `X-Request-Id` in the answer of the main request, errors included; the second one only when a step in between replaced the answer |
| `kernel.response` | 64 | `RouteMiddlewareListener::after` | route middleware, second phase |
| `kernel.response` | 20 | `Middag\Framework\Http\EventListener\InertiaResponseListener::upgradeRedirect` | 303 for redirects after PUT, PATCH or DELETE on Inertia requests; a POST redirect keeps its status; `X-Middag-Accepted` in a full page visit that the action answered |
| `kernel.response` | 0 | `ResponseListener` | `Response::prepare()` |
| `kernel.response` | -10 (7.4 `#[Cache]`) | `CacheAttributeListener::onKernelResponse` | cache headers |
| `kernel.response` | -15 | `CorsListener::onResponse` | CORS headers and `Vary: Origin`, error responses included; below the 7.4 cache listener, see the note under the table |
| `kernel.response` | -20 | `Middag\Framework\Http\EventListener\InertiaResponseListener::addVary` | `Vary: X-Inertia` on every response |
| `kernel.response` | -100 | `XsrfCookieListener` (FW-021) | token cookie, authenticator composition only |
| `kernel.response` | -128 | `ErrorListener::removeCspHeader` | Symfony's, drops the CSP header of the debug error page |
| `kernel.response` | -200 | `Middag\Framework\Http\EventListener\SecurityHeadersListener` (FW-025) | fixed headers on every response |
| `kernel.response` | -1000 | session Cache-Control listener (FW-021) | private on a response that used the session |
| `kernel.response` | -1001 | `SaveSessionListener` (FW-021) | saves the session, standalone composition only |
| `kernel.response` | -20000 | `Middag\Framework\Http\EventListener\InertiaResponseListener::keepAccepted` | takes `X-Middag-Accepted` away when the address is no longer the one that the action answered |
| `kernel.exception` | 20000 | `Middag\Framework\Http\EventListener\InertiaResponseListener::actionFailed` | the answer is not of the action |
| `kernel.exception` | 66 | `UnmatchedAddressListener` | take the address out of the 404 and the 405 of the router, before the log |
| `kernel.exception` | 64 | `WrappedExceptionUnwrapListener` (FW-010) | unwrap Messenger wrappers |
| `kernel.exception` | 62 | `ValidationFailedListener` (FW-019) | turn a failed `#[Map*]` into the validation answer, after the unwrap and above `ErrorListener` |
| `kernel.exception` | 0 | `ErrorListener::logKernelException` | status mapping and log level (FW-010) |
| `kernel.exception` | -64 | `ExceptionRenderListener` (FW-010) | envelope, problem+json or host page |
| `kernel.exception` | -128 | `ErrorListener::onKernelException` | no-op, its controller is `null` |
| `kernel.finish_request` | 0 | `LocaleListener::onKernelFinishRequest` | Symfony's, restores the parent request's locale in the router context |
| `kernel.finish_request` | 0 | `ControllerLifecycleListener::restore` | after a sub-request, gives a shared controller it reached the parent request back (`setRequest()`) |
| `kernel.terminate` | -1024 | `Middag\Framework\Kernel\EventListener\HttpResetServicesListener` (FW-016) | calls `services_resetter->reset()` after every other terminate listener; never registered in a worker (FW-008) |
| `kernel.terminate` | -2048 | `Middag\Framework\Http\EventListener\RequestIdListener::end` (amendment of 2026-12-28) | the id of before is back: a kernel can run inside a message |

`InertiaResponseListener` is split in two methods, `upgradeRedirect` at 20 and `addVary` at -20, and `CorsListener::onResponse` runs at -15, for one reason: Symfony 7.4's `CacheAttributeListener` (-10) skips the `vary` of a `#[Cache]` when the response already has a `Vary` header. A `Vary` added by Inertia or CORS above -10 would therefore silently drop `#[Cache(vary: [...])]`. Both headers are added below the cache listener, and the cache `Vary` is kept on 7.4 and on 8.x. The test is `KernelVaryTest` (`aCacheVaryAndTheInertiaVaryAreBothOnTheResponse`, `aCorsPolicyVaryDoesNotHideTheCacheVary`), with the same expected value on both lines.

`CorsListener::onResponse` only adds `Access-Control-*` and `Vary`, so its place below `ResponseListener` (`Response::prepare()`) does not matter: `prepare()` does not read them.

`CorsListener::onRequest` runs before the router, so it finds the policy itself: it matches the path with the `Access-Control-Request-Method` through the same matcher and reads the `#[Cors]` attribute of the matched controller. A route without `#[Cors]` gets no preflight answer. The preflight reads the attribute from the class (a service id is mapped to its class by the `middag.controller_classes` parameter that `ControllerLocatorPass` sets) and never builds the controller.

A request without an `Origin` header is not a CORS request: it gets no CORS header, even from a wildcard policy, as browsers and NelmioCors treat it (`CorsListenerTest::aRequestWithoutAnOriginGetsNoCorsHeadersFromAWildcardPolicy`).

`kernel.controller_arguments` has no listener of the framework. A 304 from `#[Cache]` runs at 10 (7.4) or -10000 (8.1), which is before the payload resolver (0 in 7.4, -10100 in 8.1). A validation error never replaces a cache hit. `#[Cache]` headers on the response are applied at -10 in 7.4 and at 10000 in 8.1, so on 8.x a route middleware `after()` (64) and the CORS listener see the cache headers already set.

### Order: gate, then route middleware, then arguments

- Order is fixed: access gate (priority 128), route middleware first phase (64), controller lifecycle (40), argument resolution, controller call.
- It holds because both listeners run on `kernel.controller`, and `HttpKernel` resolves arguments after that event and before `kernel.controller_arguments`.
- **The `condition` of a route runs before the gate (amendment of 2026-12-28).** It is part of the choice of the route, on `kernel.request`, and the gate needs the route to know what it asks. So a condition does not protect: it runs for a caller that nobody has checked. It must not read data of a person nor change anything, and who has to protect a route uses `#[Auth]`.
- **What was sent is read after the gate (amendment of 2026-12-28).** The body becomes an argument, such as a DTO of `#[MapRequestPayload]`, so a caller without the login or the capability never reaches its reading. The one thing that the gate itself reads there is the field of the CSRF token, after the login and the capability.
- A listener on `kernel.controller` cannot return a response. A refusing listener calls `Middag\Framework\Http\EventListener\RefuseController::apply(ControllerEvent $event, Response $response): void`. It does two things:
  - `$event->setController(static fn (): Response => $response)`, so the argument resolver reads a closure with no parameters and the original action's arguments are never resolved. No attributes are passed, so Symfony recomputes them from the closure (none). The grouped-by-class shape of 7.4 and the flat list of 8.1 never come into play;
  - `$event->stopPropagation()`, so later `kernel.controller` listeners do not run.
- A listener may also refuse by throwing an `HttpExceptionInterface`. Both ways reach the same renderer.
- The route middleware cannot wrap the controller on `kernel.controller_arguments`. By then argument resolution has run, and the three bad outcomes in the Context are back.
- The controller is instantiated before the gate. `HttpKernel` calls `getController()` before it dispatches `kernel.controller`, so the constructor dependencies of a controller are built for a caller the gate is about to refuse. A controller constructor has no side effect: it stores its dependencies and does nothing else.
- Adapters do not get a way to reorder this. See the reserved range below.

### Route middleware: two phases over events

`Middag\Framework\Http\Contract\RouteMiddlewareInterface` has two methods. The contract is not an onion: there is no `$next` callable.

```php
interface RouteMiddlewareInterface
{
    /** Runs on kernel.controller, after the gate and before arguments. A Response refuses the request. */
    public function before(Request $request): ?Response;

    /** Runs on kernel.response. Returns the same Response or a replacement. */
    public function after(Request $request, Response $response): Response;
}
```

`Middag\Framework\Http\Middleware\AbstractRouteMiddleware` implements both methods as no-ops, so a middleware overrides only what it needs.

- **Declaration.** `#[Middleware(Foo::class, Bar::class)]` keeps its shape: class-strings, repeatable, on classes and methods. The accumulation rules stay: class level from the root ancestor down, then method level, traits included, the same class runs once at its outermost position, interfaces are refused. `RouteMiddlewareStack` collects the list.
- **Resolution.** Each class is resolved from the locator `middag.route_middleware_locator` that `Middag\Framework\Kernel\Container\RouteMiddlewareLocatorPass` builds from the services tagged `middag.route_middleware` (FW-022). `RouteMiddlewareInterface` is autoconfigured with the tag. There is no zero-argument `new` fallback.
- **Load-time check.** The route loader checks every `#[Middleware]` entry. A class that does not exist, does not implement the interface, or is not in the locator throws a `LogicException` that names the route and the class. The failure is at boot, not on the first request.
- **First phase.** `RouteMiddlewareListener::before` (priority 64) calls `before()` outermost first. The first non-null `Response` refuses through `RefuseController` and stops the loop. The instances whose `before()` ran are stored in the request attribute `_middag_route_middleware`.
- **Second phase.** `RouteMiddlewareListener::after` (priority 64 on `kernel.response`) reads that attribute and calls `after()` on those instances, innermost first. A middleware that refused does not get `after()`. The outer ones do, on the refusal response. That is what an onion would do.
- **Same request object.** `before()` receives the request the arguments are resolved from. A change made there reaches the action's arguments.
- **No exception catching.** A middleware cannot catch an exception from the action. To translate one, write a `kernel.exception` listener. `after()` sees the rendered error response, because `kernel.response` also runs for responses made from exceptions.

### Controller resolution

- `Middag\Framework\Http\Controller\LocatorControllerResolver extends Symfony\Component\HttpKernel\Controller\ContainerControllerResolver`. That is the pattern FrameworkBundle uses for its own `ControllerResolver`.
- The injected container is not the full container. It is a service locator, built by a compiler pass, of every service tagged `controller.service_arguments`. Controller classes are autoconfigured with that tag (`ControllerInterface` and `#[AsController]`).
- `instantiateController(string $class)` does two things beyond the parent:
  - a class that is not in the locator throws a `LogicException` that tells the developer to register it as a service. The parent would run `new $class()`, which skips injection and `setContainer()`;
  - an `AbstractController` with no container set throws a `LogicException`, as in FrameworkBundle's resolver (FW-022, Controller bases).
- A route with no `_controller` attribute makes `HttpKernel` throw `NotFoundHttpException`, which the exception listeners render as the 404 envelope (FW-010). A controller class that is not registered as a service fails when the routes are loaded, at boot (FW-019).
- A static action (`Class::method` with a static method) is not a case the resolver can refuse: `ControllerResolver` catches the error from `instantiateController()` and returns `'Class::method'` when the method is static. The route loader therefore refuses a static action with a `LogicException` when the routes are loaded (FW-019).
- Route closures are kept. `_controller` may be a `Closure`, and `ControllerResolver::getController()` returns it as is.
- A resolver written from scratch needs written proof that this class does not meet a requirement. None is known.

### Controller result

`ControllerResultListener` on `kernel.view` turns a controller result into a response:

- an `array`, a `JsonSerializable` or a plain object becomes a `JsonResponse`;
- `null`, a scalar or a string is not handled. `HttpKernel` then throws `ControllerDoesNotReturnResponseException`, which is a `LogicException`. A forgotten `return` is a loud error.
- An action declared `void` is Symfony's call and differs by line: from 8.2 on Symfony answers 204 for it; on 7.4 and 8.1 it is the same `LogicException` as a forgotten `return`. The framework adds nothing on top (`KernelControllerReturnTest::aVoidActionFollowsSymfony`).

### `#[Cache]`

- `#[Cache]` is Symfony's `Symfony\Component\HttpKernel\Attribute\Cache`, applied by `CacheAttributeListener`. The framework has no cache-header code of its own.
- `symfony/expression-language` stays in `suggest`. The suggestion text names both uses: route conditions and `#[Cache]` expressions.
- The route loader checks each `#[Cache]` it meets. If `etag`, `lastModified` or `if` is a string (or an `Expression` on 8.x) and `ExpressionLanguage` is not installed, it throws a `LogicException` that names the route, the option and `composer require symfony/expression-language`. A `Closure` or a `DateTimeInterface` (8.x) needs no package and passes. Symfony itself fails only when the first request evaluates the expression.
- 7.4 and 8.1 differ and the framework follows each:
  - `if` and closure or `Expression` values exist only in 8.x. On 7.4 the attribute constructor rejects them, and that error is Symfony's;
  - the attribute is repeatable only in 8.x. The documentation does not repeat it;
  - 7.4 applies it on `kernel.controller_arguments` (10) and `kernel.response` (-10). 8.x applies it through attribute events dispatched by `ControllerAttributesListener`: `kernel.controller_arguments.<Cache>` from `kernel.controller_arguments` at -10000, and `kernel.response.<Cache>` from `kernel.response` at 10000, in reverse attribute order.
- The access gate runs before `#[Cache]`, so an unauthenticated caller cannot get a 304 from a conditional header.

### Extension point for adapters (`@api`)

An adapter extends the kernel only through Symfony's own tags. It does not subclass or reimplement the kernel and does not call the dispatcher directly.

| Need | Tag or attribute | Rules |
|---|---|---|
| React to a kernel event | `kernel.event_listener` (`event`, `method`, `priority`) or `kernel.event_subscriber`; `#[AsEventListener]` and `EventSubscriberInterface` are autoconfigured (FW-007) | `RegisterListenersPass` reads them |
| Resolve an action argument | `controller.argument_value_resolver` with `priority` and optional `name`; `controller.targeted_value_resolver` for `#[ValueResolver]` | adapter priority is above -50 (the service resolver) so the adapter sees an argument before the service lookup |
| Contribute route middleware | `middag.route_middleware` (FW-022) | resolved through the locator |

Reserved range: a listener that is not in the `Middag\Framework\` namespace must not use priority 64 or above on `kernel.controller`. `Middag\Framework\Http\DependencyInjection\ReservedListenerPriorityPass` fails the compile with the service id and the priority. The pass is registered in `PassConfig::TYPE_BEFORE_REMOVING` at priority -10, after `RegisterListenersPass` (FW-007). It does not read tags itself: it reads the `addListener` method calls that `RegisterListenersPass` wrote on the `event_dispatcher` definition (event name, priority and callable). Those calls already hold the resolved event name, so a listener typed on `ControllerEvent` with no `event` attribute (the event is inferred from the type of the method) is read as `kernel.controller`, and so is a tagged subscriber. A listener added with `addListener()` on the dispatcher at runtime is outside the compiled container and not seen. The pass is a compile-time guard, not a runtime guarantee. The namespace is matched as a prefix with its separator (`Middag\Framework\`), so a neighbouring namespace such as `Middag\FrameworkX\` is foreign. A component that declared its own class inside `Middag\Framework\` would pass the check; under the threat model of FW-020 the component's code is trusted and the pass guards against configuration errors, so the prefix is kept, as in the WordPress adapter's post-compile check.

Two limits of this extension point:

- Host access reaches the gate through the access ports (the authenticator and capability ports of FW-020, which the gate calls at 128). An adapter listener sits at 63 or below, after the route middleware, so a host access check is a port and not a listener: a listener cannot keep a check ahead of the middleware.
- An adapter listener that needs the request set on the controller (`setRequest()`) runs below priority 40, after `ControllerLifecycleListener`.

An adapter that needs to act before the gate has two ways. A listener on `kernel.request` is outside the reserved range: below priority 32 it runs after the router and reads `_route`. For a decision about who the caller is or what the caller may do, the adapter implements the authenticator or capability port (FW-020), which the gate calls. The Moodle web-service token step is this case.

### PSR-15 edge (optional)

- `Middag\Framework\Http\Psr15\Psr15RequestHandler implements Psr\Http\Server\RequestHandlerInterface`. It converts the PSR-7 request to HttpFoundation, calls `HttpKernelInterface::handle()` with the main request type and `catch: true`, and converts the response back.
- It exists for one case: a plugin that composes PSR-15 middleware around the kernel. The plugin composes its own PSR-15 middleware around `Psr15RequestHandler`. No host entry point goes through it.
- **A file that somebody sent is not a page of the application (amendment of 2026-12-28).** `Middag\Framework\Http\Response\FileResponse` (`@api`) is the one answer for it: a download, or a picture of a short list (PNG, JPEG, GIF, WebP) that opens in the page after its content was read. SVG is not in the list, because it may hold a script, and a PDF is a download, unless the route declares it with `pdf()`, which opens only a content that begins as a PDF (amendment of 2026-12-29). Each product built this answer by hand, and one that forgets a header lets a page sent by somebody run in its address.
- A PSR-7 response cannot stream. `StreamedResponse` and `BinaryFileResponse` reach the PSR-7 edge buffered. The documentation says so and points streaming code to the HttpFoundation entry.
- `Psr15RequestHandler` does not call `terminate()`. The code that emits owns it.

### Host entry and emission

- Hosts enter at HttpFoundation: `Request` in, `Response` out.
- `Middag\Framework\Http\Contract\ResponseEmitterInterface` has one method, `emit(Response $response): void`. The framework default, `Middag\Framework\Http\SapiResponseEmitter`, calls `$response->send()`.
- A host ships its own emitter when the host has already sent headers or owns the end of the request. A host emitter follows these rules, which the conformance kit of FW-024 checks:
  - **Header replace policy (host exception).** The first value of each header name is sent with `replace = true` and the later values with `replace = false`. `Set-Cookie` is always appended. Symfony's `sendHeaders()` replaces only `Content-Type`, so a header the host already sent (cache control, for example) would be sent twice.
  - **Body.** It calls `$response->sendContent()`. It never casts the body to a string. `StreamedResponse` and `BinaryFileResponse` stream.
  - **End of request.** It does not call `fastcgi_finish_request()` or `flush()`. `Response::send()` does, and the host owns the end of the request.
  - **Headers already sent.** It skips status and headers, still emits the body, and writes a warning to the injected logger.
- The entry code is: build the `Request`, `handle()`, `emit()`, then `terminate($request, $response)`.
- Host signatures that change:

  | Host | Signature |
  |---|---|
  | Moodle `Kernel::handle(?string $baseUrl = null): void` | builds the HttpFoundation request, calls the plugin's framework kernel, emits through the host emitter, calls `terminate()` |
  | Moodle `Kernel::handleReturning(?string $baseUrl = null)` | returns `Symfony\Component\HttpFoundation\Response`; no PSR-7 type and no PSR-7 factory built from globals appear in the signature |
  | Moodle `Kernel::handleRequest(...)` | takes `Symfony\Component\HttpFoundation\Request` and returns `Response` |
  | Moodle response emission | the host's `ResponseEmitterInterface` implementation |
  | WordPress `WpRestKernel::handle(string $controllerClass, string $action, WP_REST_Request $request): WP_REST_Response` | keeps the WordPress types at its edge; it builds an HttpFoundation request, calls the plugin's framework kernel and converts the `Response` to `WP_REST_Response`; it has no argument resolution, middleware chain or invocation of its own |
  | WordPress `WpRestKernel::authorize(...): true\|WP_Error` | stays as the `permission_callback` adapter; it calls the single access decision function of FW-020, so the callback and the gate cannot disagree |
  | WordPress `WpHttpKernel` | does not extend a framework kernel class; the platform checks move to the authenticator, capability and CSRF ports (FW-020, FW-021); the entry takes and returns HttpFoundation types |
  | WordPress `PhpSapiEmitter` and its `status/header/redirect/write/terminate` interface | implement the framework `ResponseEmitterInterface` |

- The host builds the `Request` with its base path and trusted proxies. The kernel has no base path option.
- On a host, only the serving plugin's host entry (FW-016), decided from the request the host received, handles as `HttpKernelInterface::MAIN_REQUEST`. The host entry is `Kernel::handle()`, or `handleReturning()` when the entry emits the response itself. Every other `handle()`, `handleRequest()` or `handleReturning()` in the request, of any plugin and also of the serving one, passes `HttpKernelInterface::SUB_REQUEST`, with the plugin's `Session` attached by the adapter, so its main-request-only listeners write nothing. A request of no plugin has no main request. The Moodle `Kernel::handle()`, which emits and calls `terminate()`, throws a `LogicException` outside the host entry.

### The standalone runtime has no kernel class of its own and no PSR-15 pipeline

- The standalone runtime uses Symfony's `HttpKernel` directly, with `emit()` and `terminate()`.
- Sessions and CSRF run as listeners (FW-021, FW-025), so the standalone runtime has no kernel class of its own and no PSR-15 pipeline in front of the kernel. `tests/Http/Session/SessionCsrfListenerParityTest` (FW-021) proves the listener composition holds the guarantees below.
- The test proves, with the standalone composition and no PSR-15 middleware:
  - the session starts before the gate reads it, and hardened cookie options reach the storage;
  - an unsafe method with no valid token is refused with 403 and `error=csrf_token_mismatch`, for form and JSON requests;
  - a valid token, a safe method and an opted-out route pass;
  - flash data survives exactly one redirect;
  - a response that used the session is private;
  - a route that requires login with no authenticator fails closed: 401, and the action never runs.

### Vendor types in public code

- The public boundary is not PSR-only. Symfony HttpFoundation (`Request`, `Response`, `Cookie`), HttpKernel and Routing attributes (`#[Route]`, `#[AsController]`, `#[MapRequestPayload]`, `#[MapQueryString]`, `#[MapUploadedFile]`, `#[Cache]`, `#[WithHttpStatus]`, `#[WithLogLevel]`) are public API of the framework in the 7.4 to 8.x range.
- Domain and controller code may use the attributes of `symfony/dependency-injection`: `#[Autowire]`, `#[AsAlias]`, `#[Exclude]`, `#[When]`, `#[Lazy]`, `#[Target]`, `#[AsTaggedItem]`, `#[AutoconfigureTag]`. This is the reason the framework has no `#[Lazy]` of its own (FW-022).
- PSR interfaces stay where PSR is the contract: PSR-3 logging, PSR-14 events, PSR-15 and PSR-7 at the optional edge, PSR-16 cache, PSR-18 HTTP client.
- A vendor class marked `@internal` is never used in framework public signatures. The set of allowed vendor packages stays closed and is checked by deptrac (`composer check:portability`).

### Dependencies

- `symfony/event-dispatcher` and `symfony/routing` are `require` entries of their own, not only transitive ones. `symfony/http-kernel` stays `^7.4 || ^8.1`.
- `symfony/psr-http-message-bridge` and `nyholm/psr7` serve only the optional edge and the hosts that accept PSR-7.

## Symfony/Laravel reference

Versions checked: Symfony 7.4 (`http-kernel` v7.4.25, `http-foundation` v7.4.25, `event-dispatcher` v7.4.17, `dependency-injection` v7.4.25, `routing` v7.4.24, `framework-bundle` v7.4.24, `expression-language` v7.4.25) and Symfony 8.1 (`http-kernel` v8.1.13, `http-foundation` v8.1.13, `event-dispatcher` v8.1.5, `dependency-injection` v8.1.13, `routing` v8.1.12, `framework-bundle` v8.1.12, `expression-language` v8.1.13). Laravel is `laravel/framework` v13.45.0. Every line below was opened in each tree. A "same" in a column means the line is the same in 7.4 and 8.1.

| Behaviour | Symfony 7.4 | Symfony 8.1 |
|---|---|---|
| `HttpKernel::handle()`: `\Error` escapes unless `handleAllThrowables`; `RequestExceptionInterface` becomes `BadRequestHttpException` before the `$catch` test | `http-kernel` `HttpKernel.php:64`, `:79-84` | `HttpKernel.php:67`, `:82-87` |
| `handleRaw()` order: request, controller, arguments, controller_arguments, view, response | `HttpKernel.php:167-217`, `filterResponse()` `:224-233` | `HttpKernel.php:170-222`, `filterResponse()` `:229-238` (passes controller metadata) |
| A response set on `kernel.request` skips the controller; `kernel.controller` has no response channel | `HttpKernel.php:170-175`; `Event/RequestEvent.php:40` | `HttpKernel.php:173-178`; `Event/RequestEvent.php:40` |
| `ControllerEvent::setController()`; `$attributes` is grouped by class | `Event/ControllerEvent.php:54-79`, `getAttributes()` `:88` | `Event/ControllerEvent.php:58-90` (flat list; grouped is deprecated, `:61-69`), `getAttributes()` `:99` |
| Argument resolution reads the replaced controller's reflector | `HttpKernel.php:187`; `Event/ControllerEvent.php:70-76` | `HttpKernel.php:191`; `Event/ControllerEvent.php:83-87` |
| No-response error is a `LogicException` | `HttpKernel.php:212`; `Exception/ControllerDoesNotReturnResponseException.php:17` | `HttpKernel.php:217`; same file `:17` |
| `terminate()` dispatches `kernel.terminate` | `HttpKernel.php:111-115` | `HttpKernel.php:114-118` |
| Request type constants | `HttpKernelInterface.php:24-25` | same |
| Request exceptions that mean 400 | `http-foundation` `Exception/RequestExceptionInterface.php:19`; `BadRequestException.php:17`; `JsonException.php:19`; `SuspiciousOperationException.php:18` | same |
| Controller resolver extends the container resolver; `has()`/`get()` then `new` | `Controller/ContainerControllerResolver.php:33-53`; `Controller/ControllerResolver.php:150-152` | same |
| FrameworkBundle extends `ContainerControllerResolver` and checks the container | `framework-bundle` `Controller/ControllerResolver.php:23-36` | same |
| `_controller` as a `Closure` or an object is returned as is | `Controller/ControllerResolver.php:82-88` | same |
| Argument resolver constructor and the default list | `Controller/ArgumentResolver.php:41-48`, `:131-140` | same |
| Resolver tags, priorities and names in FrameworkBundle | `framework-bundle` `Resources/config/web.php:53-105` | `web.php:56-115` (adds `RequestHeaderValueResolver`) |
| `ControllerArgumentValueResolverPass` needs `argument_resolver`, reads tags and `kernel.debug` | `DependencyInjection/ControllerArgumentValueResolverPass.php:35-65` | same |
| Controller locator: tag, `setPublic(true)`, locator per action | `DependencyInjection/RegisterControllerArgumentLocatorsPass.php:54-56`, `:219` | same |
| `ServiceValueResolver` reads the locator by `_controller` | `Controller/ArgumentResolver/ServiceValueResolver.php:33-56` | same |
| Kernel service wiring (`http_kernel`, `request_stack`) | `framework-bundle` `Resources/config/services.php:88-106` | `services.php:44-62` |
| Listener wiring (`response_listener`, `exception_listener`, cache listener) | `web.php:110`, `:141`, `:152` | `web.php:117`, `:148`, `:166`; `kernel.controller_attributes_listener` `:159` |
| `router_listener` | `routing.php:196` | `routing.php:188` |
| Pass registration | `FrameworkBundle.php:143-150`, `:161-162`, `:190` | `FrameworkBundle.php:171-172`, `:177`, `:196` |
| `RouterListener` at priority 32; 404 and 405 mapping | `EventListener/RouterListener.php:113`, `:180-191`, `:209` | same |
| `MethodNotAllowedHttpException` sets `Allow` | `Exception/MethodNotAllowedHttpException.php:24` | same |
| `LocaleListener`: `_locale` from the route to `Request::setLocale()`, subscribed events | `EventListener/LocaleListener.php:32-40`, `:48-54`, `:78-88`; `framework-bundle` `Resources/config/web.php:117-125` | `LocaleListener.php:32-40`, `:48-54`, `:78-88`; `web.php:124-132` |
| The controller is resolved before `kernel.controller`; no controller is a `NotFoundHttpException` | `HttpKernel.php:178-180` | `HttpKernel.php:181-183` |
| A static action comes back from `getController()` as `'Class::method'` when `instantiateController()` fails | `Controller/ControllerResolver.php:126-137` | same |
| `RegisterListenersPass` infers the event from the method type, then writes one `addListener` call per listener and per subscriber event | `event-dispatcher` `DependencyInjection/RegisterListenersPass.php:70-76`, `:111`, `:161`, `:188-193` | `RegisterListenersPass.php:89-95`, `:130`, `:180`, `:207-212` |
| `ErrorListener`: constructor, status mapping, null controller does nothing, priorities | `EventListener/ErrorListener.php:39-45`, `:48-73`, `:77-80`, `:150-158` | same |
| `ResponseListener` calls `prepare()` | `EventListener/ResponseListener.php:56`, `:59-62`; `http-foundation` `Response.php:244` | `ResponseListener.php:56`, `:59-62`; `Response.php:250` |
| `RegisterListenersPass`: tags and default priority | `event-dispatcher` `DependencyInjection/RegisterListenersPass.php:65`, `:88`, `:127` | `RegisterListenersPass.php:84`, `:107`, `:146` |
| `CacheAttributeListener` applies the attribute | `EventListener/CacheAttributeListener.php:41-46`, `:51-92`, `:95-122`, `:193-198` | `CacheAttributeListener.php:33-36`, `:38-68`, `:116-129` (`class_exists(..., false)` `:118`) |
| `#[Cache]` expressions need `ExpressionLanguage` at first use | `CacheAttributeListener.php:67-73`, `:207-212` | `CacheAttributeListener.php:138`, `:152`, `:158`, `:281-286` |
| `#[Cache]` options and repeatability | `Attribute/Cache.php:23-26`, `lastModified` `:76`, `etag` `:86` (strings only) | `Attribute/Cache.php:26` (repeatable), `lastModified` `:86`, `etag` `:98`, `if` `:140` |
| Attribute events and their priorities | not available | `EventListener/ControllerAttributesListener.php:32-42`, `:78-94` (reverse order), `:115-124` (controller and arguments -10000, response, view, exception 10000); `DependencyInjection/ControllerAttributesListenerPass.php:23-34` |
| 304 from `#[Cache]` replaces the controller | `CacheAttributeListener.php:77-80` | `CacheAttributeListener.php:163-166` |
| `RequestPayloadValueResolver` subscribes to `kernel.controller_arguments` | `Controller/ArgumentResolver/RequestPayloadValueResolver.php:48`, `:197` (priority 0) | `RequestPayloadValueResolver.php:53`, `:216` (priority -10100) |
| `Response::send()` flushes and finishes the request | `http-foundation` `Response.php:400-416` | `Response.php:405-421` |
| `sendHeaders()` replaces only `Content-Type`; `Set-Cookie` appends | `Response.php:344`, `:354`, `:364` | `Response.php:349`, `:359`, `:369` |
| `sendContent()` and streaming | `Response.php:386`; `StreamedResponse.php:113`; `BinaryFileResponse.php:315`; `EventStreamResponse.php:37` | `Response.php:391`; `StreamedResponse.php:113`; `BinaryFileResponse.php:320`; `EventStreamResponse.php:37` |
| DI attributes allowed in domain code | `dependency-injection` `Attribute/Autowire.php:25`, `Lazy.php:15`, `Exclude.php:20`, `Target.php:23`, `AsTaggedItem.php:20`, `AutoconfigureTag.php:20` | same |
| Laravel: route middleware onion runs before the controller resolves its parameters | `Illuminate/Routing/Router.php:824-835`; `Routing/ControllerDispatcher.php:38-59`; `Pipeline/Pipeline.php:128-150` | not applicable |
| Laravel: global middleware onion (analogue of the PSR-15 edge) | `Illuminate/Foundation/Http/Kernel.php:164-172` | not applicable |
| Laravel: controller `#[Middleware]` name | `Illuminate/Routing/Attributes/Controllers/Middleware.php:8-21` | not applicable |
| Laravel: result to response conversion (analogue of the view listener) | `Illuminate/Routing/Router.php:933-956` | not applicable |
| Laravel: cache headers as middleware (no attribute) | `Illuminate/Http/Middleware/SetCacheHeaders.php:50` | not applicable |

`symfony/psr-http-message-bridge` is not in the checked trees. The PSR-15 edge has no Symfony counterpart, and its conversion behaviour is the bridge's own.

## Deliberate exceptions

| Exception | Reason |
|---|---|
| `#[Middleware]` runs in two phases, not as Laravel's onion with `$next`, and it takes only class-strings (no `only`, `except` or closures). | An onion that owns the call to the controller must resolve the arguments itself and re-dispatch `kernel.controller_arguments`. That re-implements `HttpKernel::handleRaw()`. It also hides the arguments from the listeners that read them, such as the payload resolver. Two phases on `kernel.controller` and `kernel.response` use the official extension points and keep middleware ahead of argument resolution. Laravel's `only`/`except` are covered by choosing the class or the method that carries the attribute. |
| The `LocatorControllerResolver` refuses a class that is not a registered service. | `ContainerControllerResolver` falls back to `new $class()`. That skips constructor injection and `setContainer()`, and it needs the full container to be public. |
| `HttpKernel` is built with `handleAllThrowables: true`. | The default (`false`) lets a `\Error` escape the kernel. Every error must reach the renderer and the log. |
| Host emitters replace the first value of each header. | Moodle and WordPress send their own headers before the plugin runs. Symfony's `sendHeaders()` appends every header except `Content-Type`, which would duplicate them. |
| Host emitters do not call `fastcgi_finish_request()` or `flush()`. | `Response::send()` does both. The host runs code after the plugin and owns the end of the request. |
| Inertia listeners (303 promotion, `Vary: X-Inertia`) have no Symfony equivalent. | The Inertia protocol needs a 303 after PUT, PATCH or DELETE on an Inertia request and a `Vary` on every response, errors included. They are named listeners, not kernel code. |
| WordPress keeps `WP_Error` for authorization and `WP_REST_Response` at its edge. | WordPress REST requires a `permission_callback` result and a REST response type. The plugin's framework kernel does the work in between. |
| `RouteMiddlewareInterface::after()` cannot catch an exception. | An exception is a `kernel.exception` concern. Catching it in a middleware would need the onion rejected above. |
| The framework does not use `framework-bundle`. | It copies the bundle's service wiring (`HttpKernelFactory`) and keeps the ids, tags and priorities. Hosts do not run a Symfony application kernel. |
| Reserved priority range on `kernel.controller`. | The gate and the route middleware must not be reordered by an adapter listener. FW-020 fixes the gate at 128; this record fixes the middleware at 64. Symfony allows any priority. The pass is a compile-time guard of the order, and a listener added at runtime escapes it. |
| `kernel.controller_arguments` has no framework listener, and `#[Cache]` outranks payload validation in both versions. | A 304 must not be replaced by a validation error. This is the order Symfony's own priorities give. |
| `kernel.controller_arguments` | -20000 | `Middag\Framework\Http\EventListener\InertiaResponseListener::actionRuns` | the action is still that one, so it runs next |

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| The kernel is Symfony `HttpKernel`; services, tags and priorities as in the wiring table | tests/Http/HttpKernelWiringTest; session and CSRF listener priorities: tests/Http/Session/RequestSessionListenerTest (128), tests/Http/Session/SaveSessionListenerTest (-1001), tests/Http/Session/SessionCacheControlListenerTest (-1000), tests/Http/DependencyInjection/CsrfServicesTest (118, -90, -100) | coded |
| No framework class shares a short name with a class of the HttpKernel component | tests/Architecture/NoVendorNameCollisionTest | coded |
| `\Error` in a controller renders as a 500 envelope (`handleAllThrowables`) | tests/Http/KernelThrowableHandlingTest | coded |
| `RequestExceptionInterface` is a 400: invalid host, malformed JSON, invalid method override; 404 and 405 with `Allow` | tests/Http/KernelRequestErrorMappingTest | coded |
| Route matching, trailing-slash and scheme redirects, request context | tests/Http/KernelRouterParityTest | coded |
| A sub-request runs the gate and the route middleware | tests/Http/KernelSubRequestTest | coded |
| `terminate()` dispatches `kernel.terminate` after the response is emitted | tests/Http/KernelTerminateTest | coded |
| Order gate, route middleware, arguments: a refusing middleware leaves an uncoercible route value, a DTO and a service argument untouched | tests/Http/EventListener/RouteMiddlewareOrderTest (`aRefusingMiddlewareRunsNoResolverNoServiceConstructionNoDeserialization`) | coded |
| The `condition` of a route runs before the gate, and the body of a request that the gate refuses is not read for a DTO | tests/Http/EventListener/RouteAccessOrderTest (`theConditionOfARouteRunsBeforeTheGate`, `whatWasSentIsReadOnlyAfterTheGate`) | coded |
| A gate refusal stops the middleware and the lifecycle listener | tests/Http/EventListener/RefuseControllerTest | coded |
| A capability the logged-in user lacks is refused by the gate before any middleware runs | tests/Http/EventListener/RouteAccessOrderTest (`aLoggedInUserWithoutTheCapabilityIsRefusedByTheGateBeforeAnyMiddleware`) | coded |
| A shared controller gets the parent request back when a sub-request finishes | tests/Http/EventListener/ControllerListenersTest (`aSharedControllerGetsTheParentRequestBackWhenASubRequestFinishes`) | coded |
| The controller is built before the gate, so a refused request still builds its constructor dependencies (the order the clause states) | tests/Http/EventListener/RouteAccessOrderTest (`theControllerIsBuiltBeforeTheGate`) | coded |
| `RefuseController` replaces the controller, clears its attributes on 7.4 and 8.1, stops propagation and skips argument resolution | tests/Http/EventListener/RefuseControllerTest | coded |
| Two-phase contract: `before` outermost first, `after` innermost first, outer `after` on a refusal, `after` on error responses, request changes reach arguments | tests/Http/EventListener/RouteMiddlewareOrderTest | coded |
| `#[Middleware]` accumulation along ancestors and traits, single run per class, interface refused | tests/Http/Routing/RouteMiddlewareStackTest | coded |
| An unknown, wrong-type or unregistered middleware class fails at route load with route and class named | tests/Http/Routing/RouteMiddlewareLoadTest | coded |
| Adapter listeners at priority 64 or above on `kernel.controller` fail the compile, whether tagged with `event`, tagged with no `event` and typed on `ControllerEvent`, or from a subscriber, and so does a listener in a neighbouring namespace (`Middag\FrameworkX\`); a listener added at runtime is not seen | tests/Http/DependencyInjection/ReservedListenerPriorityPassTest | coded |
| Adapter listener, subscriber and value resolver tags take effect, with priority | tests/Http/AdapterExtensionPointTest | coded |
| The controller resolver uses the locator, refuses an unregistered class, checks the container of controller bases, accepts route closures | tests/Http/Controller/LocatorControllerResolverTest | coded |
| A static action is refused at route load with a `LogicException` | tests/Http/Controller/LocatorControllerResolverTest (`aStaticActionIsRefusedAtRouteLoad`) | coded |
| A route with no `_controller` is the 404 envelope; an unregistered controller class fails at boot | tests/Http/ControllerNotFoundTest | coded |
| `LocaleListener` sets the request locale from the route's `_locale` after the router and restores the parent locale on `kernel.finish_request` | tests/Http/KernelLocaleTest | coded |
| The kernel matches the Symfony `HttpKernelTest` cases that apply: a controller that does not return a `Response`, `kernel.view`, an exception in a listener | tests/Http/HttpKernelParityTest | coded |
| Array, `JsonSerializable` and plain object become JSON; `null` and scalars are a `LogicException` | tests/Http/KernelControllerReturnTest | coded |
| `#[Cache]` applies etag, last-modified, `if` and 304 on 7.4 and 8.1 | tests/Http/CacheAttributeWiringTest | coded |
| `#[Cache]` with an expression and no `symfony/expression-language` fails at route load with a clear message | tests/Http/CacheAttributeExpressionTest | coded |
| `Vary: X-Inertia` on every response, error responses included | tests/Http/KernelVaryTest | coded |
| A redirect after PUT, PATCH or DELETE is promoted to 303 on an Inertia request only; a POST redirect and a non-Inertia request keep their status | tests/Http/Inertia/InertiaProtocolConformanceTest (`redirectAfterPutPatchDeleteIs303`, `otherRedirectsAreUntouched`) | coded |
| CORS preflight with the route policy before authentication; CORS and cache headers on error responses | tests/Http/KernelResponseFinalizationTest | coded |
| The PSR-15 handler converts both ways and does not call `terminate()` | tests/Http/Psr15/Psr15RequestHandlerTest | coded |
| The default emitter sends status, headers and body | tests/Http/SapiResponseEmitterTest | coded |
| Host emitter rules: first-value replace, `Set-Cookie` append, `sendContent()`, no finish-request, headers already sent (kit `Http\Conformance\ResponseEmitterConformanceTestCase` in `src/Http/Conformance`, FW-024) | tests/Conformance/ResponseEmitterDefaultsTest | coded |
| `StreamedResponse` and `BinaryFileResponse` stream through the emitter | tests/Http/Emitter/StreamedResponseEmitTest | coded |
| A file that somebody sent leaves as a download, or as a picture or a declared PDF when its content is one; the name writes no header; it leaves in pieces and is closed | tests/Http/Response/FileResponseTest | coded |
| The standalone composition keeps session, CSRF, flash and fail-closed login with no PSR-15 pipeline | tests/Http/Session/SessionCsrfListenerParityTest | coded |
| No class under `src/` calls `Request::createFromGlobals()` | tests/Architecture/NoRequestFromGlobalsInSrcTest | coded |
| A controller and a service using `#[Autowire]`, `#[Target]`, `#[AsController]` and `#[MapRequestPayload]` compile and run on 7.4 and 8.1 | tests/Http/DomainVendorAttributesTest | coded |
| The vendor dependency set stays closed | `deptrac.yaml` run by `composer check:portability` | coded |

## Consumer impact

**middag-io/moodle**
- Entry points take and return HttpFoundation: `handleReturning()` returns `Response`, `handleRequest()` takes `Request`, and no PSR-7 factory is built from globals (table in Host entry and emission).
- The Moodle adapter ships its own `ResponseEmitterInterface` implementation with the first-value replace policy and `sendContent()`, and calls `terminate()`.
- The Moodle gate becomes the authenticator and capability ports of FW-020. It is not a kernel subclass or a lifecycle override. Moodle code that registers kernel behaviour does it with `kernel.event_listener`, `kernel.event_subscriber` and `controller.argument_value_resolver` tags, and keeps listeners on `kernel.controller` below priority 64.
- Route middleware written against `process($request, $next)` is rewritten as `before()` and `after()`.
- `preHandle()` is declared by Moodle's `MoodleControllerInterface`, not by the generic controller contract. The Moodle adapter registers its own `kernel.controller` listener below priority 64 that calls it after the gate, and the course and page-context checks of `require_login($course, $cm)` move there. A controller constructor has no side effect, because the controller is built before the gate.

**middag-io/wordpress**
- `WpRestKernel` and `WpHttpKernel` own no argument resolution, middleware chain or invocation. They convert at the edge and call the plugin's framework kernel (table in Host entry and emission).
- `permission_callback` keeps returning `true|WP_Error` from the single access decision function, so it cannot disagree with the gate.
- The adapter's emitter implements the framework's `ResponseEmitterInterface`, with the host replace policy.
- Each plugin that runs its own kernel in the process registers listeners on its own container. Priority 64 and above on `kernel.controller` is reserved here too.

**Demo**
- The standalone shell enters through Symfony's `HttpKernel`, `emit()` and `terminate()`. It has no kernel class of its own and no PSR-15 session or CSRF middleware. `domain/` uses `#[Middleware]`, `#[Cache]`, `#[MapRequestPayload]` and Symfony DI attributes with no host class.
- The same domain code runs on all three shells. The end-to-end suite (permission denied, CSRF 403, queue, scheduled task) is the proof that the listener composition holds the guarantees listed in the standalone clause.

**Boilerplates**
- The Moodle and WordPress boilerplates show the entry code (build request, `handle()`, `emit()`, `terminate()`), one `#[Middleware]` class with both phases, and an adapter listener tag below priority 64.
- A boilerplate that needs `#[Cache]` with an expression lists `symfony/expression-language` in `require`. The route loader reports a missing package at boot.
