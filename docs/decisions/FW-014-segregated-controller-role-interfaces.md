---
title: 'Segregated controller role interfaces'
status: accepted
date: 2026-07-24
last-updated: 2026-12-04
lang: en
domains: [framework, http]
deciders: [leadership]
decision: 'ControllerInterface is the union of two host-neutral role interfaces, container awareness and request handling (setRequest() and a preHandle() hook that runs after the access gate); access is not a controller role, and handle(), which only Moodle''s page flow calls, belongs to Moodle''s own controller contract.'
related: [FW-002, FW-015, FW-020, FW-022, middag-php-wordpress:WP-001]
enforced_by:
  mdgstan: []
  docs: []
---

# FW-014: Segregated controller role interfaces

## Context

A controller contract that bundles container wiring, the request cycle and the access gate fits the standalone kernel and Moodle, and does not fit hosts whose dispatch is a registration model, such as WordPress REST. There, one controller registers several endpoints and reports failures in its own protocol. The framework must not model any one host's dispatch.

A controller contract that also carries the access gate has the same problem. If the kernel forwards `#[Auth]` to the controller through `setRequireLogin()`, `setRequireCapabilities()` and `setRequireCapabilityRequirements()`, each controller applies it in its own lifecycle. That puts the access decision in a different place on each host, in a different order. FW-020 moves the decision into one function and one listener, so the controller has nothing to receive.

## Decision

The controller contract is the union of two host-neutral role interfaces:

| Role | Interface | Surface |
|---|---|---|
| Container awareness | `ContainerAwareInterface` | `setContainer(Psr\Container\ContainerInterface $container): ?Psr\Container\ContainerInterface`, which returns the previous container, with the signature of `AbstractController` in FW-022 |
| Request handling | `RequestHandlingInterface` | `setRequest(Request $request): void` and `preHandle(): void`, with the `setRequest()` signature of `AbstractController` in FW-022 |

- A host whose dispatch model is not the kernel's request cycle implements only the roles it can serve. The framework gains no host-shaped surface. A role fixes method signatures, not how a failure is reported.
- **Access is not a role.** `AuthorizationAwareInterface`, `CapabilityRequirementAwareInterface` and `PublicRouteAwareInterface` leave the framework, with their methods `setRequireLogin()`, `setRequireCapabilities()`, `setRequireCapabilityRequirements()` and `disableAuthentication()`. The kernel does not forward access to a controller. Login, capability and CSRF are decided by the listener of FW-020, before the controller is called.
- **`preHandle()` stays, as a hook with no access meaning.** `ControllerLifecycleListener` (FW-001) calls `setRequest()` and, for a controller that implements `RequestHandlingInterface`, `preHandle()`, on `kernel.controller` at priority 40: after the access gate (128) and the route middleware refusal phase (64), before argument resolution. `preHandle()` therefore never runs for a refused request, and it must not decide access. The host entry that needs it is the Moodle page controller: it sets up the page and course context there (`configureRoute()`, `completeRoute()`), which no generic port can express and which must run before the action.
- **`handle()` leaves the framework.** The framework kernel never calls it. The host entries that need it are all in Moodle, and each calls it from its own flow:
  - the page `render()` path calls `handle()` to resolve the context and set up `$PAGE` for the course or activity module and to apply the enrolment check of `require_login($course, $cm)`;
  - `setForm()` builds a form outside a kernel route and calls the page lifecycle itself;
  - the API controller base calls `handle()` after its own token step to resolve the context.

  `handle()` therefore lives on Moodle's own controller contract, `MoodleControllerInterface` in `middag-io/moodle`, as a separate piece that no other host implements. It runs no generic login, capability or CSRF check. An entry that runs outside a kernel route and needs those checks calls `AccessRequirementReader` and `AccessGate::decide()` (FW-020).
- Code that receives a controller cannot assume every role and checks for the one it needs.

## Symfony/Laravel reference

Versions: `symfony/http-kernel` 7.4.25 and 8.1.13, `symfony/framework-bundle` 7.4.24 and 8.1.12, `laravel/framework` 13.45.0.

| Our piece | Symfony / Laravel name | 7.4 | 8.1 | Behaviour that differs between 7.4 and 8.1 |
|---|---|---|---|---|
| A controller is any callable, with no contract | `ControllerResolverInterface::getController()` called by `HttpKernel::handleRaw()` | `http-kernel` `HttpKernel.php:178` | `HttpKernel.php:181` | none |
| No access or lifecycle method on the controller; events instead | `ControllerEvent`, dispatched on `kernel.controller` | `HttpKernel.php:183` | `HttpKernel.php:187` | none |
| Container awareness | `AbstractController::setContainer()`, `implements ServiceSubscriberInterface` | `framework-bundle` `Controller/AbstractController.php:59`, `:64` | `Controller/AbstractController.php:61`, `:66` | none |
| Laravel controller base: middleware and one call hook | `Illuminate\Routing\Controller::middleware()`, `callAction()` | `Routing/Controller.php:23`, `:52` | same | not applicable |
| Laravel dispatch of a controller | `Illuminate\Routing\ControllerDispatcher::dispatch()` | `Routing/ControllerDispatcher.php:38` | same | not applicable |

## Deliberate exceptions

- **The framework keeps a controller contract at all.** Symfony has none and Laravel has a base class. The contract exists for the kernel to hand a request and a container to controllers that do not extend the framework's base. It carries no behaviour.
- **Moodle owns `handle()`, outside the framework.** The framework keeps no method that only one host calls. Moodle's page and course context have no generic equivalent, and the host entries listed above call `handle()` from Moodle's own flow.
- **`preHandle()` stays although only Moodle needs it.** The kernel calls it after the gate and it carries no access, so keeping it in `RequestHandlingInterface` adds no host-shaped surface a second host would have to fake. A host that does not need it implements an empty body or only the container role.
- **`ContainerAwareInterface::setContainer()` takes the PSR container.** Symfony's `AbstractController::setContainer()` takes the same type and returns the previous container. FW-022 owns the controller base and its member list. `ControllerInterface` is implemented by `AbstractController` and by the host bases that extend it.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| The controller contract is the union of the two roles | tests/Http/Contract/ControllerInterfaceSegregationTest (controllerInterfaceComposesTheTwoRoles) | planned |
| The access flags and the access role interfaces are gone | tests/Http/Contract/ControllerInterfaceSegregationTest (controllerInterfaceHasNoAccessFlags) | planned |
| An adapter may adopt a single role | tests/Http/Contract/ControllerInterfaceSegregationTest (anAdapterMayAdoptASingleRoleWithoutTheLifecycle) | coded |
| The kernel injects the container and the request, and calls `preHandle()` after the gate and the middleware refusal phase | tests/Http/EventListener/ControllerLifecycleListenerTest (preHandleRunsAfterTheGateAtPriority40) | planned |
| A refused request never reaches `preHandle()` | tests/Http/EventListener/ControllerLifecycleListenerTest (aRefusedRequestSkipsPreHandle) | planned |
| The framework kernel never calls `handle()` | tests/Http/EventListener/ControllerLifecycleListenerTest (theKernelNeverCallsHandle) | planned |
| `handle()` is on Moodle's own contract | middag-io/moodle tests/Http/Contract/MoodleControllerInterfaceTest (handleBelongsToTheMoodleContract) | planned |

## Consumer impact

**middag-io/moodle**

- `MoodleControllerInterface` declares `handle()`. The controller base keeps the page and course steps in `preHandle()` and `handle()` and drops its `setRequireLogin()` and `setRequireCapabilities()` implementations. The framework gate decides login, capability and CSRF.
- A controller that calls `setRequireLogin()` or `setRequireCapabilities()` itself declares `#[Auth]` instead.

**middag-io/wordpress**

- The REST controller base implements the container role only. Its `setRequireLogin()` and `setRequireCapabilities()` implementations are removed: the permission callback decides through the shared function (FW-020). It needs no request-injection role, because the REST stack hands it the request.

**Demo**

- The shared `domain/` controllers extend the framework base and implement no role.

**Boilerplates**

- Controllers extend the framework base. The boilerplates implement no access role and no lifecycle method.
