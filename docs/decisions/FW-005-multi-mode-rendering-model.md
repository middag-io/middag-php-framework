---
title: 'Multi-mode rendering, no template engine'
status: accepted
date: 2026-04-05
last-updated: 2026-12-04
lang: en
domains: [framework, http, rendering]
deciders: [leadership]
decision: 'Host page, Inertia SPA and JSON API coexist, chosen per controller; the framework ships no template engine.'
related: [FW-006, FW-002, middag-php-ui:UI-002]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/rendering-mode-selection.md]
---

# FW-005: Multi-mode rendering, no template engine

## Context

A trivial settings screen does not justify a full SPA round-trip, and a rich screen is too much for a bare server-rendered page. The framework also has to decide whether page composition belongs to it or to the UI contract package.

| Design | Why not |
|---|---|
| Every screen through the SPA | A settings screen pays for a bundle and a round-trip it does not need. |
| Every screen as server-rendered HTML only | Rich screens lose the SPA model. |
| A template engine owned by the framework, in the style of Blade or Twig | It duplicates the page contract that ui already defines, and the framework would own a second composition layer. |
| Three modes that coexist, chosen per controller, with no template engine; composition belongs to ui's page contract | Chosen. |

## Decision

- Three rendering modes coexist:
  - **Host page:** HTML in the host's look, produced by the host adapter.
  - **Inertia SPA page:** a ui page contract sent through the Inertia protocol (FW-006).
  - **JSON API:** a JSON response.
- Each controller picks its mode through the base class it extends and the response it returns. `AbstractController` serves page and mixed controllers. `AbstractApiController` serves JSON-only controllers. One extension may mix all three. The SPA is never mandatory.
- `AbstractController::response()` (a member of the controller base that FW-022 owns, which reads only subscribed ids; `AbstractApiController extends AbstractController`) returns JSON for array data or when the kernel's single JSON-client detection (`Middag\Framework\Http\Request\ExpectsJson::check()`) says the request expects JSON (FW-020, Refusal; the exception renderer of FW-010 reads the same detection), and a plain `Response` otherwise. `AbstractApiController` always answers JSON, whatever the request says.
- The framework ships no template engine and requires none. `composer.json` carries no template engine in `require`, `require-dev` or `suggest`.
- Page composition is ui's declarative page contract. HTML in the host's look is the host adapter's job, not the framework's.
- Table and widget builders are not part of the framework. Consumers use ui's builders.
- The mode-selection table and the rendering anti-patterns live in the reference page listed in `enforced_by`.

## Symfony/Laravel reference

Packages: `symfony/*` 7.4 is v7.4.25 (`framework-bundle` v7.4.24), 8.1 is v8.1.13 (`framework-bundle` v8.1.12); `illuminate/*` is v13.45.0.

| Behaviour | Reference |
|---|---|
| Symfony's base controller offers `json()` and `render()` side by side, so a controller picks its output per action | FrameworkBundle `Controller/AbstractController.php` `json()` 7.4 `:150`, 8.1 `:152`; `render()` 7.4 `:282`, 8.1 `:279` |
| Twig is an optional service of the base controller; without it `render()` throws `LogicException` | `AbstractController.php` 7.4 `:80`, `:453-454`; 8.1 `:82`, `:458-459` |
| A controller may return something that is not a `Response`; the kernel offers it to `kernel.view` listeners | HttpKernel `HttpKernel.php` 7.4 `:199-200`; 8.1 `:204-205` (7.4 hands the event the `ControllerArgumentsEvent`; 8.1 hands it `ControllerArgumentsMetadata` and deprecates the old property) |
| Laravel: the router turns an array or an `Arrayable` return into a JSON response, anything else into a response | `illuminate/routing` `Router.php` `toResponse()` `:933`, JSON branch `:952` |
| Laravel: `view()` and `json()` are two answers of the same response factory | `illuminate/routing` `ResponseFactory.php` `view()` `:85`, `json()` `:103` |

Difference between 7.4 and 8.1: none that changes the framework's behaviour. The `kernel.view` event is dispatched on both, and only the way it carries the controller's arguments changes.

## Deliberate exceptions

- **No template engine, where both Symfony and Laravel ship one.** Symfony treats Twig as optional (above). Laravel ships Blade. Here page composition is a data contract (ui), so a second composition layer would only duplicate it.
- **Host-page mode depends on the adapter.** The framework can only hand over a response; producing HTML in the host's theme is the adapter's job.
- **No kernel-wide content negotiation.** Mode is chosen by the controller base class and its return value. A controller that wants one URL to answer HTML and JSON calls `response()`, which asks the same single detection as the exception renderer and has no negotiation of its own.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| Page and API controller bases | tests/Http/Controller/AbstractControllerTest, tests/Http/Controller/AbstractApiControllerTest | coded |
| Return value picks the response: array and object become JSON, a `Response` passes through | tests/Http/KernelControllerReturnTest | coded |
| `response()` follows the single JSON-client detection; `AbstractApiController` answers JSON for a request that does not ask for it | tests/Http/Controller/AbstractControllerTest (`isJsonHonoursTheAcceptHeader`, `responseReturnsJsonWhenTheClientWantsJson`), tests/Http/Controller/AbstractApiControllerTest (`isJsonIsAlwaysTrue`) | implemented |
| The three modes mix in one extension | tests/Http/Controller/AbstractControllerTest (`responseReturnsJsonForArrayData`, `responseReturnsPlainResponseForScalarHtmlRequests`), tests/Http/Inertia/InertiaFactoryTest | coded |
| No template engine dependency (`twig/twig`, `symfony/twig-bundle`, `symfony/twig-bridge`, `illuminate/view`, `mustache/mustache`, `smarty/smarty`, `latte/latte`) in `composer.json` | tests/Tooling/NoTemplateEngineDependencyTest | implemented |

## Consumer impact

- **middag-io/moodle:** host-page controllers produce HTML through Moodle's output layer in the adapter. SPA and JSON controllers use the framework bases unchanged.
- **middag-io/wordpress:** host-page controllers produce HTML through WordPress rendering in the adapter. The same bases serve SPA and JSON controllers.
- **Demo:** shows all three modes on the same domain code: one host page, one Inertia page, one JSON endpoint.
- **Boilerplates:** each controller extends the base that matches its mode. No boilerplate adds a template engine.
