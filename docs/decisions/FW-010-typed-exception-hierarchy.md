---
title: 'One framework exception family that is an HTTP exception, with Symfony owning status and log'
status: accepted
date: 2026-04-05
last-updated: 2026-12-28
lang: en
domains: [framework, exceptions, http]
deciders: [leadership]
decision: 'Every failure crosses layers as a MiddagException, which implements Symfony HttpExceptionInterface; Symfony ErrorListener (controller null) owns status conversion and logging, with the level from #[WithLogLevel]; one own-named listener renders through the pluggable ExceptionRendererInterface and reaches the original class through getPrevious(); one code table gives the envelope error and the problem+json type.'
related: [FW-001, FW-002, FW-003, FW-019, FW-020, FW-021, FW-022, FW-025]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/exception-hierarchy.md]
---

# FW-010: One framework exception family that is an HTTP exception, with Symfony owning status and log

## Context

The kernel has to turn any failure into the right HTTP response, and write one log line for it, without a growing chain of type checks. Callers and log readers need to see what kind of failure happened, whatever host the code runs on.

Three things have to be settled together:

- **Who owns status and log.** Symfony already has the machinery: `ErrorListener` converts a throwable to an HTTP exception (from `exceptionsMapping` or `#[WithHttpStatus]`) and logs it with a level from `#[WithLogLevel]`. The framework needs that to work for its own exceptions, for the consumer's exceptions and for third-party ones, with no second copy of the rules.
- **Who renders.** The body (JSON envelope, problem+json, host page) depends on the host, so it stays in the framework and in the host's renderer. It must not be a Symfony error-controller sub-request.
- **One vocabulary.** The `error` field of the JSON envelope, the `type` of a problem+json body and the log level have to come from the exception class and the status, not from a string typed in each place. `ErrorListener` reads a status only through `HttpExceptionInterface`, an attribute or a mapping. An exception with its own `getStatusCode()` that does not implement the interface is a 500 for Symfony, and an attribute or mapping on a subclass would override the class status.

Rejected alternatives:

| Alternative | Why not |
|---|---|
| Root extends `HttpException` | The status becomes a constructor argument of each instance, so the class does not fix it, and every subclass inherits a constructor that is not a domain constructor. |
| Own status method only, own precedence listener | A second status and log implementation next to `ErrorListener`; `#[WithHttpStatus]`, `#[WithLogLevel]` and `exceptionsMapping` would be ignored. |
| Extend a host exception base (Moodle's) | Ties the domain to one host. |
| Let foreign exceptions cross layers unwrapped | The kernel cannot read their status. |

## Decision

### The root

`Middag\Framework\Exception\MiddagException` is abstract and extends `RuntimeException`. It implements `Symfony\Component\HttpKernel\Exception\HttpExceptionInterface`:

```php
abstract class MiddagException extends RuntimeException implements HttpExceptionInterface
{
    public function getStatusCode(): int { return 500; }   // each subclass fixes its own
    public function getHeaders(): array { return []; }      // 405 Allow, 401 WWW-Authenticate, ...
    public function getErrorCode(): ?string { return null; } // null: the code comes from the status table
}
```

- The status is per class, not per instance. A subclass overrides `getStatusCode()`.
- `getHeaders()` is for headers that belong to the failure (`Allow`, `WWW-Authenticate`, `Retry-After`).
- Every throwable declared in `src/` descends from this root.
- A foreign exception is wrapped into the matching framework exception where it is caught, with the original as `previous`.
- A write that repeats a primary or a unique key raises `MiddagDuplicateRecordException`, on every connection, and its message carries no text of the database, which names the value. The connection kit has the clause.
- `#[WithHttpStatus]` is not used on a `MiddagException` subclass: `ErrorListener` skips it for an `HttpExceptionInterface`, so it would be silently ignored. A test refuses it.

Classes, in the framework:

| Class | Status | `error` code | Log level |
|---|---|---|---|
| `MiddagException` (root), `MiddagInfrastructureException`, `MiddagPersistenceException`, `MiddagDuplicateRecordException` (extends `MiddagPersistenceException`), `MiddagLifecycleViolationException` | 500 | `server_error` | `error` |
| `MiddagDomainException` | 400 | `http_error` | `info` |
| `MiddagConflictException` (extends `MiddagDomainException`): the moment does not allow the action | 409 | `conflict`, or the one that a subclass declares to say why | `info` |
| `MiddagNotFoundException` | 404 | `not_found` | `info` |
| `MiddagValidationException` | 422 | `validation_failed` | `info` |
| `MiddagAuthenticationException` | 401 | `unauthorized` | `notice` |
| `MiddagAuthorizationException` | 403 | `forbidden` | `notice` |
| `MiddagCsrfTokenMismatchException` (extends `MiddagAuthorizationException`) | 403 | `csrf_token_mismatch` | `warning` |

### Status: Symfony `ErrorListener`

`Symfony\Component\HttpKernel\EventListener\ErrorListener` is registered with `controller: null`, so `onKernelException()` does nothing (it returns at the first line when the controller is null) and the framework renders itself. Its other arguments:

- `logger`: in every composition, `Middag\Framework\Logging\FailSafeLogger(Middag\Framework\Logging\RedactingLogger(inner))`. `RedactingLogger` runs the context and the message through `SecretRedactorInterface` (FW-025, Logging and rendering), so a record with `password` or `token` in its context never reaches the inner logger with the value. `FailSafeLogger` swallows any throwable from what it wraps, so a failing logger never replaces the response; the short line that it leaves is in FW-025, Logging and rendering. A host binds only `inner` (its PSR-3 logger); the composition adds the two decorators, and a logger without redaction is never passed to `ErrorListener`. The trace in a record carries no argument values. With no PSR-3 logger bound, nothing is logged, as in Symfony.
- `debug`: the host's debug decision. Only `true` counts; the environment is never read.
- `exceptionsMapping`: the entries of the container parameter `middag.exceptions_mapping` first, then the framework defaults (same shape as Symfony's: class to `log_level`, `status_code`, `log_channel`; every entry has the three keys). The first entry whose class matches by `instanceof` wins (`ErrorListener` walks the map in order), so a host entry for a class that a default also matches decides. A host or plugin adds its foreign exception classes there.

Framework defaults, log level only (no status):

| Class | Level |
|---|---|
| `NotFoundHttpException`, `MethodNotAllowedHttpException`, `BadRequestHttpException` | `info` |
| `AccessDeniedHttpException` | `notice` |

Status precedence is the order of `ErrorListener::logKernelException()`, with no code of ours on top:

1. A matching `exceptionsMapping` entry with a `status_code` that differs from the exception's own status. The throwable is replaced by `HttpException::fromStatusCode()` with the original as `previous` and the original's headers. This is the operator override.
2. The exception's own `getStatusCode()`/`getHeaders()` (every `MiddagException`, every Symfony HTTP exception).
3. `#[WithHttpStatus]` on a foreign exception that is not an `HttpExceptionInterface` (for example Symfony's `AccessDeniedException`, which carries `#[WithHttpStatus(403)]`).
4. Anything else is a 500.

`RequestExceptionInterface` becomes `BadRequestHttpException` in Symfony's `HttpKernel` and routing failures become `NotFoundHttpException`/`MethodNotAllowedHttpException` in `RouterListener`, so no framework code repeats those two conversions.

### Log: one line, level from the class

`ErrorListener` writes the one log line of a failure. The framework adds no log line of its own: `DefaultExceptionRenderer` and host renderers do not log. The level is resolved in Symfony's order:

1. `exceptionsMapping[class].log_level`;
2. the nearest `#[WithLogLevel]` on the class or a parent (`MiddagException` declares `error`; the 4xx classes above override it);
3. Symfony's default: `critical` for a non-HTTP exception or a status of 500 or more, `error` below 500.

Rules:

- Every concrete `MiddagException` subclass in `src/` resolves to a declared level; a test reads it by reflection.
- A class with status 500 or more never declares a level below `error`.
- A 4xx class logs below `error`, so a refusal does not page anyone but stays in the audit trail.
- A foreign exception that reaches the kernel without a status logs at `critical`.

### Unwrapping a Messenger failure

`Middag\Framework\Http\EventListener\WrappedExceptionUnwrapListener` is tagged on `kernel.exception` at priority `64`, so it runs before `ErrorListener`. When the throwable is a `WrappedExceptionsInterface` (such as `HandlerFailedException`), it:

1. flattens the wrapped exceptions with `getWrappedExceptions(null, true)`, which also peels nested buses;
2. picks the one with the highest status (a `HttpExceptionInterface` reports its own status, anything else counts as 500); on a tie, the first in handler order;
3. calls `$event->setThrowable()` with it.

`ErrorListener` then converts and logs the exception the handler actually threw. A command handler that throws `MiddagNotFoundException` gets the same 404 a controller would.

### Rendering: an own listener over `ExceptionRendererInterface`

`Middag\Framework\Http\EventListener\ExceptionRenderListener` is tagged on `kernel.exception` at priority `-64`: after `ErrorListener` has converted and logged (priority `0`), before its no-op controller step (priority `-128`). It:

1. returns at once if the event already has a response (a host or security listener above `-64` answered);
2. reads status and headers from the event's throwable when it is an `HttpExceptionInterface`; any other throwable is a 500 with no headers. A throwable that is not an `HttpExceptionInterface` reaches this point only when `ErrorListener` found neither a mapping nor `#[WithHttpStatus]` for it. A status below 400 counts as 500, so a misdeclared exception never produces a success response;
3. resolves the **origin** (below) and the error code;
4. calls `ExceptionRendererInterface::render($origin, $request, $status, $errorCode, $message, $isJson)`, whose signature does not change, and adds the throwable's headers to the response;
5. calls `$event->setResponse()`, which stops propagation;
6. if the renderer throws, answers `new Response('Server Error', 500)`.

A `MiddagValidationException` goes to the validation response of the form decision (stored errors in `FlashedErrors`, FW-021, and a 303 for a browser with a session, otherwise the 422 envelope with `errors`) from this same listener. No other class maps a throwable to a response.

**Origin.** When `ErrorListener` wraps a throwable in an `HttpException` (mapping or `#[WithHttpStatus]`), the class a host cares about is in `getPrevious()`. The origin is the throwable itself, unless it is an `HttpException` with a previous that is not a `RequestExceptionInterface`, `ResourceNotFoundException` or `MethodNotAllowedException`; then the listener follows `getPrevious()` while that holds. Routing and request failures stay as the HTTP exception, because that is the meaningful type there. Status and headers always come from the event's throwable; the class passed to the renderer comes from the origin. A host renderer therefore tests `instanceof` on its own exception classes and `MiddagAuthorizationException` even after a mapping rewrote the status.

**Message.** For status below 500 the body carries the exception's message only when the origin is a `MiddagException` or an `HttpException` with no previous (thrown on purpose). Otherwise it carries the status text, because the message may echo client input or a driver error. One `HttpException` with no previous is not thrown on purpose: the `NotFoundHttpException` that Symfony's `HttpKernel` throws for a request with no `_controller` ("Unable to find the controller for path"). It carries the status text, and its own text stays in the log. Any other `HttpException` with no previous keeps its message, for example `HttpException::fromStatusCode(409, 'Order already paid')` from an action or the 404 of `#[MapQueryParameter]` (`ControllerNotFoundTest`). For 500 and above the body carries the status text (`Server Error` for 500), whatever the message, unless debug is on.

**Format.** `$isJson` comes from the single JSON-client detection of FW-020 (Refusal), `Middag\Framework\Http\Request\ExpectsJson::check()`: an Inertia visit is never JSON, and any other request is when `isXmlHttpRequest()`, the body is JSON (`Content-Type`), the `Accept` lists `application/problem+json`, `getPreferredFormat(null)` is `json` or a format built on it (`jsonld`, `jsonapi`, `problem`), or the route default `_format` is `json` (amendment of 2026-12-28, in FW-020). This record has no rule of its own, and `AbstractApiController` answers JSON whatever the request says (FW-005). `DefaultExceptionRenderer` emits:

- the JSON envelope `{"success": false, "error": <code>, "message": <text>}`; with host debug `true` and status 500 or more it adds a `debug` member; a 4xx never has one;
- `application/problem+json` when the request's `Accept` lists it: `{"type", "title", "status", "detail", "code"}`, plus `violations` for a 422, a list of `{"propertyPath", "title"}` entries in the shape of Symfony's `ConstraintViolationListNormalizer`. `title` is the status text, `detail` follows the message rule, `code` is the error code (an extension member that RFC 9457 allows), and `type` is `urn:middag:error:<code>`. The JSON envelope keeps `errors` for a 422: it is a different body with its own readers. An Inertia visit never gets JSON;
- a minimal HTML page otherwise, escaped; `renderHtmlPage()` is the override point for a host layout.

### One code table

`Middag\Framework\Exception\ErrorCode` is a final class with constants and two functions: `resolve(int $status, ?string $declared): string` and `problemType(string $code): string`. It is the only place that lists codes, and every layer reads it: the renderer, the validation response, the access gate and the fatal-error handler.

| Condition | `error` |
|---|---|
| status 500 or more | `server_error`, always; a declared code is ignored |
| 404 | `not_found` |
| 405 | `method_not_allowed` |
| 401 | `unauthorized` |
| 403 | `forbidden` |
| 403 declared by `MiddagCsrfTokenMismatchException::getErrorCode()` | `csrf_token_mismatch` |
| 409 | `conflict` |
| 422 | `validation_failed` |
| 429 | `rate_limited` |
| any other 4xx | `http_error` |

- `resolve()` honours a declared code only on a 4xx and only when it matches `^[a-z][a-z0-9_]*$`; otherwise it falls back to the status row.
- The problem `type` is `urn:middag:error:` plus the resolved code, so it differs per class exactly when the class declares a code. A consumer exception class gets its own `type` by overriding `getErrorCode()`.
- The access gate (FW-020) throws `MiddagCsrfTokenMismatchException`; the failed check is a 403 with `error=csrf_token_mismatch` on every target.
- `FatalErrorHandler` runs on PHP shutdown, outside the kernel, so it cannot use the listener. It uses the same envelope with `error` set to `server_error`, and keeps its correlation id as a `reference` member next to `message`.

### Listener order on `kernel.exception`

| Priority | Listener | Job |
|---|---|---|
| 64 | `WrappedExceptionUnwrapListener` | peel Messenger wrappers |
| 62 | `ValidationFailedListener` (FW-019) | turn a failed `#[Map*]` into a `MiddagValidationException` |
| 0 | `ErrorListener::logKernelException` | convert status, write the log line |
| -64 | `ExceptionRenderListener` | render and set the response |
| -128 | `ErrorListener::onKernelException` | no-op (controller `null`) |

A host listener that must answer before the framework registers above `-64`; one that only observes registers below `-64` and never runs after a response is set.

## Symfony/Laravel reference

Packages: `symfony/http-kernel` 7.4.25 and 8.1.13, `symfony/messenger` 7.4.24 and 8.1.12, `symfony/serializer` 7.4.25 and 8.1.13, `symfony/security-core` 7.4.25 and 8.1.13, `symfony/security-http` 7.4.24 and 8.1.12, `symfony/framework-bundle` 7.4.24 and 8.1.12; `laravel/framework` 13.45.0 (`Illuminate`). Every line below was opened in both trees. Where a line differs between 7.4 and 8.1, both are given.

| Behaviour | Reference |
|---|---|
| `ErrorListener` arguments (`controller`, `logger`, `debug`, `exceptionsMapping`, `loggers`) | http-kernel `EventListener/ErrorListener.php` 7.4 and 8.1 `:39-46` |
| Subscribed events: `kernel.exception` at `0` and `-128`, `kernel.response` at `-128` | `ErrorListener.php` 7.4 and 8.1 `:150-160` |
| Status conversion from `exceptionsMapping`, then from `#[WithHttpStatus]` (only when not an `HttpExceptionInterface`) | `ErrorListener.php` 7.4 and 8.1 `:53-63`, `:66-69` |
| One log call per failure | `ErrorListener.php` 7.4 and 8.1 `:71-74`; `logException()` 7.4 `:167-178`, 8.1 `:162-172` |
| Log level order: mapping, `#[WithLogLevel]`, then `critical`/`error` default | `ErrorListener.php` `resolveLogLevel()` 7.4 `:183-202` (`:185-189`, `:191-193`, `:197-201`); 8.1 `:177-196` (`:179-183`, `:185-187`, `:191-195`) |
| Attribute lookup on the class, its parents and interfaces | `ErrorListener.php` `getInheritedAttribute()` 7.4 `:238-270`, 8.1 `:232-264` |
| Controller `null` makes `onKernelException()` a no-op | `ErrorListener.php` 7.4 and 8.1 `:77-81` |
| `#[WithLogLevel]`, `#[WithHttpStatus]` | http-kernel `Attribute/WithLogLevel.php` 7.4 and 8.1 `:21-33`; `Attribute/WithHttpStatus.php` `:19-31` |
| `HttpExceptionInterface`, `HttpException`, `fromStatusCode()` | http-kernel `Exception/HttpExceptionInterface.php` 7.4 and 8.1 `:19-30`; `Exception/HttpException.php` `:19-29`, `:31-50` |
| Kernel dispatches `kernel.exception`, lets a listener replace the throwable, forces an error status on a non-error response | http-kernel `HttpKernel.php` `handleThrowable()` 7.4 `:250-287`; 8.1 `:255-292` (8.1 adds `ControllerMetadata` to the event and to `finishRequest()`/`filterResponse()`) |
| `ExceptionEvent`: `setThrowable()`; `setResponse()` stops propagation | `Event/ExceptionEvent.php` 7.4 `:57-60`, 8.1 `:58-61` (8.1 adds the `controllerMetadata` property, `:41`); `Event/RequestEvent.php` 7.4 and 8.1 `:40-45` |
| Request exception becomes `BadRequestHttpException` | `HttpKernel.php` 7.4 `:83-85`, 8.1 `:86-88` |
| Routing failures become 404 and 405 | http-kernel `EventListener/RouterListener.php` 7.4 and 8.1 `:187`, `:191` |
| `ErrorListener` service wiring in a full-stack app | framework-bundle `Resources/config/web.php` 7.4 `:141-150`, 8.1 `:148-157`; config shape `DependencyInjection/Configuration.php` `exceptions` 7.4 `:1515`, 8.1 `:1517`; `FrameworkExtension.php` 7.4 `:477-490`, 8.1 `:437-450` |
| Messenger wrapper and the flattening used by the unwrap listener | messenger `Exception/WrappedExceptionsInterface.php` 7.4 and 8.1 `:19-30`; `Exception/WrappedExceptionsTrait.php` `:32-35`, `:43-61`; `Exception/HandlerFailedException.php` `:16-41` |
| Symfony does not unwrap a handler failure | messenger `HandleTrait.php` 7.4 and 8.1 `:36-57` |
| A security exception carries its status as an attribute | security-core `Exception/AccessDeniedException.php` 7.4 and 8.1 `:22` |
| Symfony's CSRF failure is an authentication exception | security-core `Exception/InvalidCsrfTokenException.php` 7.4 and 8.1 `:20`; thrown at security-http `EventListener/CsrfProtectionListener.php` 7.4 and 8.1 `:49` |
| Problem body fields and default `type` (overridable by context) | serializer `Normalizer/ProblemNormalizer.php` fields 7.4 and 8.1 `:36-38`; body 7.4 `:96-101`, 8.1 `:108-113`; `detail` is the status text unless debug (7.4 `:100`, 8.1 `:112`) |
| Violation list as a problem body: `violations` with `propertyPath` and `title` per entry, after the problem members | serializer `Normalizer/ConstraintViolationListNormalizer.php` 7.4 and 8.1 `:60-71`, `:90`, `:98`, `:110` |
| The mapping is walked in order and the first `instanceof` match with a `status_code` wins; a throwable that is not an `HttpExceptionInterface` and has no attribute stays as it is | `ErrorListener.php` 7.4 and 8.1 `:53-69` |
| Problem body, validation branch (not used by the framework) | `ProblemNormalizer.php` 7.4 `:67-87` reads `getErrors()`; 8.1 `:67-99` reads `getNotNormalizableValueErrors()` and adds extra-attribute violations |
| Laravel: exception to HTTP exception with the original as previous | `Illuminate/Foundation/Exceptions/Handler.php` `prepareException()` `:769-785` |
| Laravel: CSRF failure is 419 | `Handler.php` `:779`; `Illuminate/Foundation/Http/Middleware/PreventRequestForgery.php` `:111` |
| Laravel: level per exception type | `Handler.php` `level()` `:410`, `mapLogLevel()` `:1209` |
| Laravel: HTTP exceptions are never reported | `Handler.php` `$internalDontReport` `:170`, with `HttpException` at `:174` |

## Deliberate exceptions

- **The root implements a Symfony interface.** The exception family otherwise depends on nothing but PHP. Honouring `#[WithLogLevel]`, `exceptionsMapping` and `ErrorListener` for framework exceptions needs `HttpExceptionInterface`, which is two methods in `symfony/http-kernel`, a package the framework already requires. The root does not extend `HttpException`, so the status stays a property of the class.
- **Status is per class.** Symfony's `HttpException` takes the status in its constructor. Here the class fixes it, so a typed `catch` also tells the status. Operators change it per class through `exceptionsMapping`, which wraps the exception and keeps the original as `previous`.
- **`#[WithHttpStatus]` does not apply to framework exceptions.** `ErrorListener` skips it for an `HttpExceptionInterface`. The attribute is for foreign exceptions only, and a test refuses it on a `MiddagException` subclass.
- **Framework 5xx exceptions log at `error`, not `critical`.** Symfony's default for a 500 is `critical`. A typed infrastructure failure is expected and handled; `critical` stays for a failure nobody typed.
- **The `ErrorListener` controller is `null`.** Symfony renders by running an error controller as a sub-request (`:96-99`). The hosts render without a sub-request (a host layout, a PSR-7 bridge), so the framework renders through its own listener and the renderer port.
- **The JSON envelope is `{success, error, message}`.** Clients read it. problem+json is added by content negotiation. `ProblemNormalizer` is not used: it needs a `FlattenException` and the serializer, and its validation branch reads different methods in 7.4 and 8.1 (`:67-87` against `:67-99`). The `type` is a URN per code, where Symfony's default is the RFC 2616 link (7.4 `:97`, 8.1 `:109`). The 422 lists `violations`, as the violation list normalizer does, and carries the framework's own `code` member as a declared extension: RFC 9457 allows extension members, and clients that branch on the error code read it there.
- **CSRF is 403 `csrf_token_mismatch`, not 419 and not an authentication failure.** Laravel answers 419 (`Handler.php:779`), which is not an IANA status; Symfony's `InvalidCsrfTokenException` is an `AuthenticationException` that a firewall turns into a login redirect. A refused token is an authorization failure that the client must not answer by logging in again.
- **The framework unwraps a Messenger failure.** Neither the kernel nor `HandleTrait` (`:36-57`) opens `HandlerFailedException`. A single command bus wraps every handler exception, so the framework peels it, with the declared rule of highest status, first on a tie.
- **4xx failures are logged.** Laravel never reports HTTP exceptions (`Handler.php:170-174`). Here a refusal is a log line at `info`, `notice` or `warning`, so denied access and CSRF mismatches leave a trail. The rule that keeps it quiet is the level, not silence.
- **Typed 4xx messages reach the client.** Symfony's problem `detail` is the status text unless debug is on (`:100` / `:112`). A `MiddagException` below 500 is written for the user, so its message is shown. A foreign or wrapped exception shows the status text.
- **The code table is fixed by status.** A class cannot rename a 5xx code. One `server_error` keeps clients from branching on internal class names; a 4xx class may declare a code because the client acts on it.
- **The fatal-error handler is not a listener.** It runs on shutdown, after the kernel is gone. It shares the code table and the envelope instead.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| Single root; each subclass fixes its status | `tests/Exception/ExceptionHierarchyTest` | coded |
| Every exception class declared in `src/` extends the root | `tests/Architecture/ExceptionRootTest` | coded |
| The root implements `HttpExceptionInterface`; `getHeaders()` default; `getErrorCode()` default | `tests/Exception/MiddagExceptionHttpContractTest` | coded |
| Code table: 5xx always `server_error`, 404, 405, 401, 403, 409, 422, 429, other 4xx, `csrf_token_mismatch`; declared-code rules | `tests/Exception/ErrorCodeTest` | coded |
| Problem `type` is `urn:middag:error:<code>` and differs only for a declaring class | `tests/Exception/ErrorCodeTest` (`problemType`) | coded |
| Every concrete subclass declares a log level; 5xx never below `error`; no `#[WithHttpStatus]` on a subclass | `tests/Architecture/ExceptionLogLevelTest` | coded |
| Status precedence: mapping, own status, `#[WithHttpStatus]` on a foreign class, 500; `MiddagException` with status 409 is 409, `#[WithHttpStatus(418)]` is 418, a `RequestExceptionInterface` is 400, a 5xx is logged once; a mapping entry of the host decides before a framework default; a foreign exception with neither mapping nor attribute is a 500 with no headers | `tests/Http/EventListener/ErrorStatusPrecedenceTest` | coded |
| In every composition the `ErrorListener` logger is `FailSafeLogger(RedactingLogger(inner))`: a 5xx with `password` and `token` in its context reaches the test logger redacted, and the trace has no argument values | `tests/Http/EventListener/ErrorListenerRedactionTest` | coded |
| One log line per failure; level from mapping, then attribute, then default; a failing logger does not change the response | `tests/Http/EventListener/ErrorListenerLoggingTest` | coded |
| Renderers do not log | `tests/Http/DefaultExceptionRendererTest` (`noLogLine`) | coded |
| `HandlerFailedException` unwrapped: nested bus, highest status, tie goes to the first | `tests/Http/EventListener/WrappedExceptionUnwrapListenerTest` | coded |
| Render listener: priorities `64`, `62`, `0`, `-64`, `-128`; skips when a response exists; renderer failure answers 500 | `tests/Http/EventListener/ExceptionRenderListenerTest` | coded |
| Origin through `getPrevious()`; routing and request failures stay the HTTP exception | `tests/Http/EventListener/ExceptionRenderListenerTest` (`theHostRendererGetsTheOriginClassStatusAndCode`, `routingFailuresStayTheHttpException`) | coded |
| Request exception is 400; unknown route is 404; wrong method is 405 with `Allow` | `tests/Http/KernelRequestErrorMappingTest` | coded |
| Symfony HTTP exception keeps its status and headers | `tests/Http/KernelSymfonyHttpExceptionTest` | coded |
| 5xx detail never reaches the client; 4xx keeps the typed message; debug only on host `true` | `tests/Http/DefaultExceptionRendererTest`, `tests/Http/KernelMiddagExceptionMessageTest` | coded |
| Wrapped foreign exception shows the status text, not its message | `tests/Http/EventListener/ErrorStatusPrecedenceTest` (`aWrappedExceptionShowsTheStatusTextNotItsMessage`) | coded |
| problem+json by `Accept`, with `violations` (`propertyPath`, `title`) and the `code` member on a 422; the JSON envelope keeps `errors`; Inertia never gets JSON; `$isJson` is the detection of FW-020 | `tests/Http/ProblemJsonRendererTest` | coded |
| CSRF failure is 403 `csrf_token_mismatch` | `tests/Http/Security/CsrfFailureRendersForbiddenTest` | coded |
| Fatal-error response uses the envelope, `server_error` and `reference` | `tests/Http/FatalErrorHandlerTest` (new case `fatalResponseUsesTheEnvelope`) | coded |

## Consumer impact

- **middag-io/moodle:**
  - its adapter exceptions extend `MiddagInfrastructureException`, and `InvalidSesskeyException` extends `MiddagAuthorizationException`; they carry the HTTP contract through the root with no change. `InvalidSesskeyException` should extend `MiddagCsrfTokenMismatchException` so a bad sesskey answers `csrf_token_mismatch`;
  - `MoodleExceptionRenderer` does not log (the listener logs the one line) and passes the resolved `$errorCode` to the inner renderer, so the 401 answer is `unauthorized`;
  - the adapter adds Moodle's own exceptions to `middag.exceptions_mapping` (`required_capability_exception` to 403, `require_login_exception` to 401, both at `notice`), so they do not log at `critical`; the renderer still receives the Moodle class as the origin;
  - the kernel's choice of logger (the container's PSR-3 logger, never `MoodleLogger`, which echoes through `debugging()`) is what it binds to `ErrorListener`;
  - no adapter code maps a throwable to a response; the listener is the only place.
- **middag-io/wordpress:**
  - its adapter exceptions follow the rule: `WordPressAdapterException` extends `MiddagInfrastructureException`, and `SettingsRenderException`, `HookRegistrationException` and `WordPressDatabaseException` extend it, so the kernel reads a 500 and `server_error` from them. Nothing to change there;
  - `WpdbConnectionAdapter` throws `WordPressDatabaseException` for a failed query; `wpdb` reports a string, not a throwable, so there is no `previous` to keep;
  - the CSRF guard throws `MiddagCsrfTokenMismatchException`, which is a 403.
- **Demo:**
  - `domain/` throws `MiddagNotFoundException`, `MiddagValidationException` and `MiddagAuthorizationException`, and relies on the shared response for all three targets;
  - the CSRF 403 case asserts `error=csrf_token_mismatch` on standalone, Moodle and WordPress.
- **Boilerplates:**
  - the exception skeleton extends the typed classes, never `RuntimeException` or a host exception;
  - it shows `getErrorCode()` on a 4xx class and `#[WithLogLevel]` on a custom class;
  - it shows `middag.exceptions_mapping` for a foreign exception.
