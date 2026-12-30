---
title: 'Inertia server side inside the framework'
status: accepted
date: 2026-04-04
last-updated: 2026-12-04
lang: en
domains: [framework, http, rendering]
deciders: [leadership]
decision: 'The framework implements the Inertia server protocol, independent of the frontend framework, with no SSR.'
related: [FW-001, FW-005, FW-016, FW-019, FW-021, middag-php-ui:UI-001]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/inertia-protocol.md]
---

# FW-006: Inertia server side inside the framework

## Context

SPA screens need a server-side implementation of a client protocol: global data, SPA-safe redirects, partial reloads and asset versioning. ui describes pages and never knows the transport, so the protocol has to live somewhere else. It must not tie the server to one frontend framework.

| Design | Why not |
|---|---|
| The protocol's server side in ui | ui would stop being a pure contract package. |
| A wire format coupled to one frontend framework | Changing the frontend would change the server. |
| The Inertia protocol with server-side rendering (SSR) | It needs a Node process next to PHP, which a host plugin cannot count on. |
| The Inertia server side in the framework, independent of the frontend framework, SPA-only | Chosen. |

## Decision

- The framework implements the server side of the Inertia protocol. It translates ui contracts and controller props into the wire format (`InertiaAdapter`, `InertiaResponse`, `InertiaFactory`, `InertiaVersionManager`). It does not depend on which frontend framework consumes the output.
- The protocol is followed as published. The framework implements:
  - detection by the `X-Inertia` header (a malformed value such as `0` or an empty string counts as a plain visit and never routes to JSON);
  - an HTML document for a first visit and a JSON page object for an Inertia visit, both with `Vary: X-Inertia` and `X-Inertia-Version`;
  - a `409` with `X-Inertia-Location` for a GET whose asset version is stale, and for `InertiaAdapter::location()`. The stale-version location is the URL the browser is on, scheme and host followed by the request URI, the same source as the page's `url`: on a request a host routed (an admin page with the route in its query, a plugin entry script) it is the host's URL, not the route's path;
  - partial reloads by `X-Inertia-Partial-Component`, `X-Inertia-Partial-Data` and `X-Inertia-Partial-Except`;
  - optional, deferred (grouped, with an optional rescue) and merge props (`X-Inertia-Reset` honoured);
  - `303 See Other` for a redirect to another Inertia page after `PUT`, `PATCH` or `DELETE` (`InertiaAdapter::redirect()` always sends 303).
- The protocol is attached at the kernel's response step by `Middag\Framework\Http\EventListener\InertiaResponseListener`, on `kernel.response` in two steps (FW-001, Event map): `upgradeRedirect` at priority 20 and `addVary` at -20. `addVary` sets `Vary: X-Inertia` below Symfony 7.4's `#[Cache]` listener so that listener does not skip a `#[Cache(vary: [...])]`. `upgradeRedirect`, on an Inertia request, promotes a redirect after `PUT`, `PATCH` or `DELETE` to 303; a redirect after `POST` and any redirect on a request that is not an Inertia visit keep their status. On an Inertia request, a redirect to another site (another scheme, host or port) is a `409` with `X-Inertia-Location`, whatever its method and status: a redirect to another site is a full page visit, so a controller may return a plain `RedirectResponse`. The cookies and the other headers of the redirect stay; a relative address, one of this site and one of a scheme that is not `http` or `https` are left as they are. It reads the request that the kernel dispatched, never one built from globals.
- **Shared props** are global data. Each one is returned by a service that implements `Middag\Framework\Http\Inertia\SharedPropsProviderInterface` (`provide(Request $request): array`), autoconfigured with the tag `middag.inertia.shared_props` and called by `InertiaRequestListener` (FW-016); a static value is a provider too. A value that costs anything is returned as a `Closure`. `InertiaManager::getShared()` returns the map raw, and `InertiaResponse` runs each closure once, only when its key is part of the response. A partial reload skips the closures of keys it did not ask for. A shared closure that returns `null` drops its key from the page. A local prop set to `null` keeps its key.
- A local prop overrides a shared prop of the same key.
- **The mount id** must be a plain HTML id, and the framework enforces it when it is set: `InertiaFactory::setAppId()` accepts only `^[A-Za-z][\w-]*$` and throws otherwise (`InertiaAppIdEscapeTest` proves it). `InertiaResponse` escapes the id and the `data-page` payload for HTML with `htmlspecialchars(..., ENT_QUOTES)`, and hex-escapes the characters of the props that can break out of a `<script>` tag.
- There is no SSR. The first paint needs JavaScript.
- The static state of the protocol's entry points (`InertiaAdapter`, `InertiaManager`, and the request stack that `InertiaFactory::currentRequest()` reads) is covered by FW-016. In every composition `InertiaRequestListener` is its single writer, on the main request (on a host, the serving plugin's), from one `InertiaConfiguration` service and the shared props providers of its own container. The page is built on `kernel.view` by that listener of the plugin's own kernel, with the event's request: a request the listener did not record (a sub-request, a guest plugin inside a served request, a request of no plugin) throws a `LogicException` that names the route, before it reads the shared props. The check never reads `InertiaFactory::currentRequest()` nor a request attribute.
- Shared props, redirect mechanics and the partial-reload wire format are described in the reference page listed in `enforced_by`.

## Symfony/Laravel reference

Packages: `symfony/*` 7.4 is v7.4.25, 8.1 is v8.1.13; `illuminate/*` is v13.45.0. The Inertia protocol is an external specification, and its Laravel adapter (`inertiajs/inertia-laravel`) is in neither vendor tree, so no file:line exists for it; the protocol sections that apply are the page object, partial reloads, asset versioning, redirects (303) and the deferred, merge and optional props. Symfony has no Inertia counterpart. The nearest Symfony pieces are the response step of the kernel and the response and header classes the protocol is written with.

| Behaviour | Reference |
|---|---|
| Response-side listener on `kernel.response` | HttpKernel `EventListener/ResponseListener.php` 7.4 and 8.1 `onKernelResponse()` `:36`, subscription `:62` |
| `Vary` header | HttpFoundation `Response.php` `setVary()` 7.4 `:1103`, 8.1 `:1102` |
| `409` and `303` status constants | HttpFoundation `Response.php` 7.4 and 8.1 `HTTP_SEE_OTHER` `:41`, `HTTP_CONFLICT` `:56` |
| A redirect response defaults to 302; the protocol needs 303 after `PUT`, `PATCH` and `DELETE` | HttpFoundation `RedirectResponse.php` 7.4 and 8.1 constructor `:35` |
| Detection by a request header, not by `X-Requested-With` | HttpFoundation `HeaderBag.php` `get()` 7.4 and 8.1 `:110`; compare `Request.php` `isXmlHttpRequest()` 7.4 `:1868`, 8.1 `:1861` |
| Laravel: `back()` and `to()` default to 302, so a plain Laravel redirect also needs the protocol's 303 | `illuminate/routing` `Redirector.php` `back()` `:45`, `to()` `:111` |

Difference between 7.4 and 8.1: none in behaviour. Only line numbers move.

## Deliberate exceptions

- **No SSR.** The first paint needs JavaScript. A host plugin has no Node process to render with.
- **Shared props are not limited automatically.** They are global data and tend to grow. Laziness is the only guard: a closure costs nothing when its key is not in the response. A size or count limit is not part of the protocol, so the framework adds none.
- **`303` is chosen by the framework, not left to the caller.** Symfony's `RedirectResponse` defaults to 302. After `PUT`, `PATCH` and `DELETE` on an Inertia request the protocol requires 303 so that the client follows with a GET.
- **A hard redirect to a non-SPA location uses `409` with `X-Inertia-Location`** for Inertia clients and a plain 302 for others. This is the protocol's rule, not Symfony's.
- **That 409 says `X-Middag-Accepted: 1` when the action took what was sent.** The client asks before it leaves a page with something typed, and the protocol does not tell a save from a refusal. `InertiaResponseListener` sets it only when the action of the route ran, after POST, PUT, PATCH or DELETE, its answer reached the listener as it was, and no validation errors wait for the next page. In doubt it says nothing, and the client asks. An action that refuses by itself says `0`. Test: `tests/Http/AcceptedVisitTest`.
- **`ResponseNormalizer` answers a circular reference with the class name.** Its circular-reference handler returns the object's fully qualified class name instead of throwing, so a prop graph with a cycle renders and the cycle shows as the class name. The class name is not a secret of the component, and a page that fails on a cycle is worse than one field that names the class.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| Version header, `Vary`, stale-version `409` with location, matching version returns JSON | tests/Http/Inertia/InertiaResponseTest (`staleVersionGetReturns409WithLocation`, `jsonResponseCarriesVaryAndVersionHeaders`, `htmlResponseCarriesVaryAndVersionHeaders`) | coded |
| Partial reload: only, except, other component, malformed header | tests/Http/Inertia/InertiaResponseTest | coded |
| Optional, deferred and merge props | tests/Http/Inertia/OptionalPropTest, tests/Http/Inertia/DeferPropTest, tests/Http/Inertia/MergePropTest | coded |
| Asset versioning | tests/Http/Inertia/InertiaVersionManagerTest | coded |
| Shared props registered as closures stay raw until the response, resolve once and skip on a partial reload | tests/Http/Inertia/InertiaManagerTest (`getSharedReturnsClosurePropsRawWithoutExecutingThem`), tests/Http/Inertia/InertiaResponseTest (`sharedClosureResolvesExactlyOnce`, `partialReloadSkipsComputeOfUnrequestedKeys`) | coded |
| HTML bootstrap hex-escapes prop metacharacters | tests/Http/Inertia/InertiaResponseTest (`htmlBootstrapHexEscapesPropMetacharacters`) | coded |
| One line per protocol item, each with the specification section in its docblock, including `303` after `PUT`, `PATCH` and `DELETE` on an Inertia request, and no promotion after `POST` or on a plain request | tests/Http/Inertia/InertiaProtocolConformanceTest | coded |
| `setAppId()` throws on an id that is not a plain HTML id; the id and the `data-page` payload are escaped in every output path | tests/Http/Inertia/InertiaAppIdEscapeTest | coded |
| A redirect to another site is a full page visit, for every method and status; one inside the site and a plain request are left as they are | tests/Http/Inertia/InertiaProtocolConformanceTest (`aRedirectToAnotherSiteIsAFullPageVisit`, `anotherSiteIsAnotherSchemeHostOrPort`, `aRedirectInsideTheSiteStaysAsItWas`, `aPlainRequestIsRedirectedToAnotherSite`) | coded |
| Protocol runs on the dispatched request, not on globals | tests/Http/Inertia/InertiaProtocolConformanceTest (`usesTheDispatchedRequest`) | coded |

## Consumer impact

- **middag-io/moodle:** the adapter registers its own shared props (identity) as `SharedPropsProviderInterface` services, which `InertiaRequestListener` calls; the listener also writes the Inertia configuration and binds the request stack after `reset()` and `flush()`, on the request the plugin serves, and nowhere else (FW-016). The flash and the CSRF token are shared after it by `FlashShareListener` and `CsrfTokenShareListener` (FW-021). The mount id is part of the configuration that `InertiaRequestListener` writes, with a valid id.
- **middag-io/wordpress:** same rules, including the single writer of FW-016. Its bootstrap closure renders the document in wp-admin or on the front end and keeps the framework's escaping of the id and the page payload.
- **Demo:** the SPA screens use the framework's Inertia layer on all targets. Shared props are provider services.
- **Boilerplates:** ship the registration of `InertiaRequestListener` with the mount id, and their shared props as provider services. Neither uses SSR.
