# Request lifecycle

The HTTP kernel is Symfony's `HttpKernel`. A request goes through Symfony's
`kernel.*` events, and the framework's own pieces are listeners on those events,
declared with `#[AsEventListener]` (the attribute is the single source of the
event, the method and the priority; `HttpKernelFactory::register()` reads it).
This page lists the events in the order they fire for one request and says where
each piece of the framework runs. A higher priority runs first. The decision
record for the event map is [FW-001](decisions/FW-001-psr15-http-kernel-boundary.md);
the argument record is [FW-019](decisions/FW-019-argument-resolution-and-input.md).

## At a glance

```
host entry          Request built once (the only place that reads the globals)
                    HttpKernel::handle($request)
kernel.request      debug mark -> CORS preflight -> default locale -> router -> locale
                    (a response set here skips everything up to kernel.response)
controller          Symfony's controller resolver, over the controller locator
kernel.controller   access gate (login, then capability) -> route middleware
                    before() -> adapter listeners -> setRequest
arguments           Symfony's ArgumentResolver, with the framework's value resolvers
kernel.controller_arguments   #[Cache] 304 -> #[Map*] payload resolver
action              the controller runs
kernel.view         array, JsonSerializable, object -> JSON (only if not a Response)
kernel.response     route middleware after() -> Inertia 303 -> prepare() ->
                    #[Cache] headers -> CORS headers -> Vary: X-Inertia
kernel.finish_request   router and locale restored
host entry          ResponseEmitterInterface::emit($response)
                    HttpKernel::terminate($request, $response)  -> kernel.terminate
```

A failure at any step before the response is built goes to `kernel.exception`
(see [Failures](#failures)); the response it produces still goes through
`kernel.response`.

## Events in order

### kernel.request

| Priority | Piece | What it does |
|---|---|---|
| 512 | `DebugMarkListener` | marks the request with the kernel's debug flag, for the renderer |
| 250 | `CorsListener::onRequest` | answers a CORS preflight with the route's `#[Cors]` policy, before authentication and before the router: it matches the path with the requested method itself. A route without `#[Cors]` gets no preflight answer. A refused origin or method is still a 204 with no `Access-Control-Allow-*` header. The policy is read from the controller class, and the preflight never builds the controller |
| 100 | `LocaleListener::setDefaultLocale` | Symfony's: default locale on the request and the router context |
| 32 | `RouterListener` | Symfony's: matches the route with `RedirectingUrlMatcher`, sets `_route`, `_controller` and the route values on the request attributes; 404, and 405 with `Allow`. A trailing-slash or scheme redirect is matched as a route whose controller answers the 301 |
| 16 | `LocaleListener::onKernelRequest` | Symfony's: the route's `_locale` reaches `Request::setLocale()` |

The session, the CSRF token and the throttling listeners of the standalone
composition run on this event as well, at their own priorities, and are added by
their own records (FW-021 and FW-025).

### Controller resolution

`LocatorControllerResolver` extends Symfony's `ContainerControllerResolver` over
the locator of the controller services (every service tagged
`controller.service_arguments`). A route with no `_controller` is a 404 with the
framework envelope. A class that is not a registered service is refused with a
`LogicException` that says to register it; a `_controller` that names a class or
method that does not exist is an `InvalidArgumentException` from Symfony's
resolver and stays a 500.

### kernel.controller

| Priority | Piece | What it does |
|---|---|---|
| 128 | `RouteAccessListener` | the access gate. It reads the requirements of whatever handler the route resolved (a controller action, an invokable, a closure) with `AccessRequirementReader` and asks `AccessGate::decide()`, which checks login and then capability; the first check that fails ends the decision. A route without `#[Auth]` requires login when an authenticator is bound and is public otherwise; `#[Auth(login: false)]` makes a route public. An Inertia visit that needs login gets a 409 with `X-Inertia-Location`, a client that expects JSON gets a 401 with `WWW-Authenticate`, a browser gets a 303 to the login URL (under the request's base path) and the requested page is saved in the session when the request carries one (a request built from PSR-7 has none yet); `#[Auth]` with no authenticator bound is a 401 for every client, never a redirect. A refused capability is a 403 (`forbidden`); a missing or throwing checker is a 403 too. Every refusal goes through `RefuseController`, so the action's arguments are never resolved and later listeners do not run. The controller and the services it injects are built before the gate decides, so a constructor must do no work with effects; the gate applies to sub-requests too. The listener receives its ports by constructor and never reads the container |
| 64 | `RouteMiddlewareListener::before` | route middleware, first phase: `before()` outermost first, the first `Response` refuses the request |
| 63 and below | adapter listeners | the extension point of a host adapter: a platform check (a CSRF opt-out, a nonce) registered with the tag of the event dispatcher. Priority 64 and above is reserved and refused when the container compiles. An adapter listener that needs the request set on the controller runs below priority 40 |
| 40 | `ControllerLifecycleListener` | hands the dispatched request (`setRequest()`) to a `RequestHandlingInterface`, after the gate and the route middleware |
| -10000 | `ControllerAttributesListener` (8.x) | dispatches per-attribute events |

### Arguments

Symfony's `ArgumentResolver` fills the arguments. The framework's own value
resolvers are tagged `controller.argument_value_resolver` with a priority:
`Request` and session (120); the Inertia entry point, a form and a form request
(110); backed enum, uid, date and the route scalar (100); the service from the
controller's argument locator (-50); the default (-100); a variadic (-150); the
guard for an untagged controller (-200); the explicit error for a closure that
asks for a service (-250). The route scalar resolver answers 404 for a value
that cannot become the declared type. A DTO is built by `#[MapRequestPayload]`,
`#[MapQueryString]` or `#[MapUploadedFile]` on `kernel.controller_arguments`.

Because the route middleware and the gate ran first, a refused request has not
parsed its body or coerced a route value.

### kernel.controller_arguments

| Priority | Piece | What it does |
|---|---|---|
| 10 (7.4) | `CacheAttributeListener::onKernelControllerArguments` | a matching `If-None-Match` or `If-Modified-Since` answers 304 before the payload is validated |
| 0 (7.4), -10100 (8.1) | `RequestPayloadValueResolver` | deserializes and validates `#[Map*]`; a failure is an `HttpException` 422 for `kernel.exception` |

On 8.x `ControllerAttributesListener` dispatches the attribute events here and
`#[Cache]` computes its 304 there.

### kernel.view

`ControllerResultListener` (0) turns an array, a `JsonSerializable` or a plain
object returned by the action into a `JsonResponse`. `null` and a scalar are not
handled: Symfony raises `ControllerDoesNotReturnResponseException` (a
`LogicException`), a 500.

### kernel.response

| Priority | Piece | What it does |
|---|---|---|
| 64 | `RouteMiddlewareListener::after` | route middleware, second phase, innermost first; runs on error responses too, and the outer middleware get `after()` on a refusal |
| 20 | `InertiaResponseListener::upgradeRedirect` | 303 for a redirect after `PUT`, `PATCH` or `DELETE` on an Inertia request |
| 0 | `ResponseListener` | `Response::prepare()` |
| -10 (7.4) | `CacheAttributeListener::onKernelResponse` | `#[Cache]` headers, for a cacheable status only |
| -15 | `CorsListener::onResponse` | `Access-Control-*` and `Vary: Origin` of the action's `#[Cors]`, on error responses too. A request without an `Origin` header is not a CORS request and gets no CORS header, even from a wildcard policy |
| -20 | `InertiaResponseListener::addVary` | `Vary: X-Inertia` on every response |
| -128 | `ErrorListener::removeCspHeader` | Symfony's: drops the CSP header of the debug error page |

The CORS and Inertia `Vary` headers are added below Symfony 7.4's cache listener
on purpose: that listener skips the `vary` of `#[Cache]` when a `Vary` header
already exists, so a `Vary` added above -10 would drop `#[Cache(vary: [...])]`.
On 8.x the attribute listener runs at 10000 and does not care; the order is the
same on both lines so the headers are too.

### kernel.finish_request and kernel.terminate

`kernel.finish_request` restores the parent request's locale and router context
after a sub-request, and `ControllerLifecycleListener::restore` gives a shared
controller that the sub-request reached the parent request back
(`setRequest()`). `kernel.terminate` is dispatched only when the host calls
`HttpKernel::terminate()` after it emitted the response; `handle()` never does
it, and neither does `Psr15RequestHandler`.

## Failures

A throwable raised on any step above (a `\Error` included, because the kernel is
built with `handleAllThrowables`) becomes a `kernel.exception` event with the
metadata of the controller that was running.

| Priority | Piece | What it does |
|---|---|---|
| 64 | `WrappedExceptionUnwrapListener` | unwraps a Messenger wrapper to the exception that carries the highest status |
| 62 | `ValidationFailedListener` | turns the 422 of a failed `#[Map*]` into the validation answer; any other status passes through |
| 0 | `ErrorListener::logKernelException` | Symfony's: the status (mapping, own status, `#[WithHttpStatus]`, 500) and the one log line; the logger is `FailSafeLogger(RedactingLogger(inner))` |
| -64 | `ExceptionRenderListener` | the envelope, problem+json or the host's renderer; an Inertia validation failure is the flash and a 303 back |
| -128 | `ErrorListener::onKernelException` | Symfony's: a no-op, its controller is `null` |

The renderer never logs, so a 5xx is logged in one place. The one other log
line is `StandaloneKernel`'s, for a throwable that escapes its PSR-15 pipeline
before the kernel (no `ErrorListener` saw it); it goes through the same
`FailSafeLogger(RedactingLogger(...))`, and it leaves with `StandaloneKernel` in
the session/CSRF lot. The body is the
envelope of [API-STABILITY](../API-STABILITY.md#error-responses): `{success,
error, message}`, or RFC 9457 when the request asks for
`application/problem+json`.

## Where the host fits

The host owns the entry point and the emitter. It builds the `Request` once (the
framework never builds one from the globals), calls `handle()`, passes the
response to `ResponseEmitterInterface::emit()` (`SapiResponseEmitter` calls
`Response::send()`, which streams a `StreamedResponse` and a
`BinaryFileResponse`) and calls `terminate()`. A host that speaks PSR-15 wraps
the kernel in `Psr15RequestHandler`, which converts the request and the response
and leaves `terminate()` to the host. A PSR-7 response cannot stream, so a
`StreamedResponse` is buffered on the PSR-15 edge and through
`StandaloneKernel`; streaming code enters through the HttpFoundation entry.

To plug into the lifecycle an adapter registers, with the container's tags, a
listener on `kernel.controller` below 64 (it runs after the gate), subscribers
of any event, and value resolvers with `controller.argument_value_resolver`. It
does not reimplement the order of the gate, the middleware and the arguments.
