---
title: 'Declarative routing and authorization'
status: accepted
date: 2026-04-04
last-updated: 2026-12-04
lang: en
domains: [framework, http]
deciders: [leadership]
decision: 'Route, auth and middleware are attributes read before the action; Symfony''s #[Route] declares the route, #[Auth] declares login and capability requirements, and the access decision is made once, by the function and listener of FW-020; the framework does not use the Symfony firewall, voters or #[IsGranted].'
related: [FW-001, FW-003, FW-005, FW-010, FW-014, FW-015, FW-018, FW-020, FW-021]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/attribute-routing-and-auth-model.md]
---

# FW-002: Declarative routing and authorization

## Context

Several entry points share one kernel and one route collection. A route's auth requirement has to be visible where the route is declared and enforced before any action code runs. Users and capabilities belong to the host, so the framework cannot own the capability model.

Four ways to model this were weighed:

1. Routes in docblock annotations parsed as strings at runtime. Rejected: no tooling checks them.
2. Imperative auth checks inside each action body. Rejected: one forgotten call opens the endpoint.
3. `symfony/security`, with its firewall and voters, as the auth model. Rejected: the firewall does not run inside Moodle or WordPress, and a second authorization model would drift from the host's.
4. PHP attributes for the route, the auth requirement and the route middleware, read by one listener before the action, with capability checks delegated to a host port. Chosen.

## Decision

Routing, auth requirements and route middleware are declared as PHP attributes on the controller.

- **Route.** The route is Symfony's `#[Route]` (FW-001). The framework adds no routing attribute of its own.
- **Auth.** `#[Auth]` carries `login`, `capabilities`, `context`, `instanceId` and `requirements`. It is repeatable. Declarations on the class, its ancestors, its traits and the method are joined, and every requirement must be granted. The semantics, the default for an undeclared route and the failure modes live in FW-020. The scope that a requirement carries is fixed in FW-018.
- **Middleware.** `#[Middleware]` declares route middleware. It runs after the access decision and before argument resolution (refusal phase) and on the response (response phase), as FW-001 fixes. Middleware are class-strings resolved through the `middag.route_middleware` locator, with no `new` fallback. A `#[Middleware]` class that does not exist, does not implement `RouteMiddlewareInterface` or is not in that locator fails at boot, when the routes load, with a `LogicException` that names the route and the class (FW-001). It is never skipped and never found out on the first request. Only a route added after the compile reaches the runtime, where the same `LogicException` aborts the request. The attribute targets classes, methods and functions, and the kernel refuses it on a function handler (a closure, a first-class callable or a named function routed by its name) with its own message, because route middleware is read from controller actions only. Without the function target PHP would raise its own attribute-target `Error` instead, which says less about the cause.
- **Capability checks.** The framework calls the host's `CapabilityCheckerInterface` (FW-020). It does not call a kernel hook that a host overrides.
- **No Symfony firewall.** The framework does not use the firewall, the voters, `#[IsGranted]` or `AccessListener` of `symfony/security-http`. It uses `symfony/security-csrf` for the CSRF token manager only (FW-021).
- **Stage order.** Access decision, then route middleware, then arguments, then the action (FW-020).

## Symfony/Laravel reference

Versions: `symfony/routing` 7.4.24 and 8.1.12, `symfony/security-http` 7.4.24 and 8.1.12, `symfony/http-kernel` 7.4.25 and 8.1.13, `laravel/framework` 13.45.0.

| Our piece | Symfony / Laravel name | 7.4 | 8.1 | Behaviour that differs between 7.4 and 8.1 |
|---|---|---|---|---|
| Route attribute | `Symfony\Component\Routing\Attribute\Route` | `routing` `Attribute/Route.php:20` | `Attribute/Route.php:18` | none |
| `#[Auth]` is repeatable and applies to class and method | `IsGranted` attribute flags | `security-http` `Attribute/IsGranted.php:24` | `Attribute/IsGranted.php:24` | none |
| Arguments of `#[IsGranted]` (listed under Deliberate exceptions) | `IsGranted::__construct()` | `Attribute/IsGranted.php:38-45` | `Attribute/IsGranted.php:38-45` | none |
| Where Symfony applies `#[IsGranted]` | `IsGrantedAttributeListener`, `kernel.controller_arguments` priority 20 | `EventListener/IsGrantedAttributeListener.php:93` | `EventListener/IsGrantedAttributeListener.php:113`, `:117` | 7.4 always uses priority 20. 8.1 uses it only when `ControllerAttributesListener` is not loaded; when it is, the check runs per attribute through `kernel.controller_arguments.<class>`, dispatched at priority -10000 (`EventListener/ControllerAttributesListener.php:115-119`, absent in 7.4). Both are after argument resolution |
| Stage order | `HttpKernel::handleRaw()` | `http-kernel` `HttpKernel.php:183`, `:187`, `:190` | `HttpKernel.php:187`, `:191`, `:195` | same order |
| Laravel route middleware and gate | `Illuminate\Routing\Controller::middleware()`; `Illuminate\Auth\Middleware\Authorize::handle()` | `Routing/Controller.php:23`; `Auth/Middleware/Authorize.php:55-59` | same | not applicable |

## Deliberate exceptions

`#[Auth]` is a different attribute from `#[IsGranted]`, with its own arguments. No Symfony argument is accepted and ignored. These `#[IsGranted]` arguments have no counterpart in `#[Auth]`:

| `#[IsGranted]` argument | Why `#[Auth]` does not have it |
|---|---|
| `attribute` (a role string, an `Expression` or a `Closure`) | The unit of authorization here is a `CapabilityRequirement`, which the host's checker interprets. The framework has no voters and no expression language for access. `#[Auth]` takes `capabilities` and `requirements` instead. |
| `subject` | A subject is built from an action argument, so the check would have to run after argument resolution. The access decision runs before it (FW-020), so an anonymous caller never triggers argument coercion or validation. A decision about one object belongs in the action or the domain, through the host's own checks. |
| `message` | The denial text comes from the exception renderer and the translator (FW-010), so it can be translated. A string in the attribute cannot. |
| `statusCode` | The refusal status follows the outcome: 401 for an unauthenticated caller, 403 for a refused capability or token. A route that must hide itself with a 404 throws it in the action. |
| `exceptionCode` | The error code in the response envelope comes from the code table of the exception class (FW-010), so clients see one set of codes. |
| `methods` | A route already declares its HTTP methods with `#[Route]`, and CSRF applies by method (FW-021). A second method filter on the access attribute would be a second place to get it wrong. |

Other exceptions:

- **An undeclared route requires login when an authenticator is bound.** Symfony and Laravel leave an unmatched route open. FW-020 gives the reason.
- **The `#[Auth(login: false)]` opt-out exists.** Symfony publishes a route with `PUBLIC_ACCESS` in `access_control`, which this model does not have.
- **The framework reads declarations along the whole class path.** FW-020 gives the reason.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| Declarations are joined across class, ancestors, traits and method | tests/Http/AuthResolutionTest (threeLevelsInheritTheTopLoginAndCapabilities) | coded |
| `#[Auth]` is repeatable | tests/Http/Attribute/AuthTest (isRepeatableAndTargetsFunctions) | implemented |
| An unknown, wrong-type or unregistered middleware class fails at route load with route and class named | tests/Http/Routing/RouteMiddlewareLoadTest (anUnknownMiddlewareFailsNamingTheRouteAndTheId, aClassThatIsNotARouteMiddlewareFailsNamingTheRouteAndTheClass, aMiddlewareThatIsNotAServiceFailsNamingTheRouteAndTheClass) | implemented |
| The access decision runs before the middleware and the arguments | tests/Http/KernelListenerOrderTest (gateThenMiddlewareThenArguments) | implemented |
| Capability checks go through the host port | tests/Http/Security/AccessGateTest (everyRequirementGoesToTheCheckerAndAllMustPass) | implemented |
| The framework has no `#[IsGranted]` reader and no firewall | tests/Http/Security/NoSymfonyFirewallTest (noClassOfTheFrameworkUsesTheSecurityHttpFirewall) | implemented |
| `#[Auth]` has none of the arguments listed above | tests/Http/Attribute/AuthArgumentsTest (hasNoIsGrantedOnlyArguments) | implemented |

## Consumer impact

**middag-io/moodle**

- Declares routes with `#[Route]` and access with `#[Auth]`. It does not override a kernel hook to apply platform attributes. It implements the two ports of FW-020.

**middag-io/wordpress**

- Declares access with `#[Auth]`. The REST permission callback reads it through the shared reader and decides through the shared function (FW-020).

**Demo**

- The shared `domain/` declares routes and access with attributes only, on all three targets.

**Boilerplates**

- Controllers declare `#[Route]` and `#[Auth]` or `#[Auth(login: false)]`. The attributes in the table above are not accepted by `#[Auth]`, so a product that needs a subject-based check writes it in the action.
