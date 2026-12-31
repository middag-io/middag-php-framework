# Works like Symfony

The framework is Symfony underneath. Where it exposes a Symfony component, an attribute or a service, the Symfony behaviour is the behaviour: the same call, the same arguments, the same result. This page states that rule and then lists, area by area, what is Symfony's own and every place the framework deliberately differs.

It is the Symfony counterpart of [Coming from Laravel](coming-from-laravel.md), which does the same for the APIs borrowed from Laravel.

## The rule

1. **A Symfony name means Symfony behaviour.** A Symfony attribute, interface, service id or event that the framework accepts behaves as it does in Symfony, call by call. When the framework cannot or will not do so, the difference is written on this page, in the section of that area. **A difference that is not on this page is a bug** — report it.
2. **A difference exists only for a reason that is written down.** Every deviation below names what it buys: a host that is not a Symfony application, a failure that would otherwise be silent, or a security default. None of them exists to be different.
3. **The framework is not Symfony FrameworkBundle.** It composes components; it does not ship the full-stack framework. What the bundle would give you and this does not is listed in [What the framework does not bring](#what-the-framework-does-not-bring).
4. **The normative text is [`API-STABILITY.md`](../API-STABILITY.md).** This page is the map; that document is the contract, and it is where each rule is stated in full.

## Dependency injection

`Symfony\Component\DependencyInjection` is the container, compiled and then frozen. `ContainerFactory` builds it, `ServiceDiscovery` registers classes with Symfony's own `registerClasses()`, and the attributes keep their meaning: `#[Exclude]`, `#[When]`, `#[WhenNot]`, `#[AsAlias]`, `#[Lazy]`, `#[Required]`, `#[Autowire]` and `#[AsEventListener]`. An interface with exactly one implementation is aliased to it, as `FrameworkBundle` does.

Differences:

- **Services are private by default and stay private.** Only two things are public in a compiled container: the ids tagged `middag.host_entry` and the facade accessors, published by `HostVisibilityPass`. A host reads the container by those ids; nothing else calls `setPublic(true)`. In the `test` environment the container also exposes `test.service_container`, the same locator of private services `FrameworkBundle` gives a test.
- **There is no bundle system.** The unit of composition is a module (`AbstractModule`, FW-022): it contributes an extension, compiler passes and its own discovery directory, and the list of modules is closed and passed in, never scanned.
- **Configuration is PHP, not YAML or XML.** A project configures services in `config/services.php`; there is no `config/packages` tree and no semantic configuration to validate.

## Events

`Symfony\Component\EventDispatcher` is the dispatcher, registered on any `ContainerBuilder` by `EventDispatcherRegistrar` the way Symfony's `ServicesBundle` registers it, under the id `event_dispatcher` and aliased to the component, the contracts and the PSR-14 interfaces. `#[AsEventListener]` and `EventSubscriberInterface` work as they do in Symfony, priorities included, and the event **name aliases** of `FrameworkBundle` are registered too: `kernel.request`, `kernel.controller`, `kernel.response`, `kernel.exception`, `kernel.terminate`, and the console's `console.command`, `console.error`, `console.terminate` and `console.signal`.

The standalone console runs on that same dispatcher, so a listener on a console event fires there as it does in a Symfony application.

Differences:

- **A second dispatcher is refused.** Registering the dispatcher twice, or over a builder that already defines one, throws a `LogicException` rather than leaving two dispatchers in one container.
- **Hooks are a separate tool.** The WordPress-style `HookManager` is not an event dispatcher and does not share its listeners. Which of the two to use, and when the host event bridge is the right one instead, is in [Events × hooks × host bridge](events-hooks-host-bridge.md).

## The HTTP kernel

The kernel is Symfony's `HttpKernel`, under the id `http_kernel`; there is no kernel class of the framework's own. The `kernel.*` events fire in Symfony's order, Symfony's `RouterListener`, `ErrorListener`, `ResponseListener` and `LocaleListener` are registered, and the kernel is built with `handleAllThrowables`, so a PHP `Error` is a 500. A host enters at `HttpKernelInterface`: build one `Request`, call `handle()`, emit, call `terminate()`. [Request lifecycle](request-lifecycle.md) lists every listener in order.

Differences:

- **The framework's own listeners are added**, each declared with `#[AsEventListener]`: the access gate, two-phase route middleware, CORS, Inertia, security headers, session and the error rendering. They are ordinary listeners at documented priorities, so a project can see them and order around them.
- **`matchRequest()` keeps the kernel's request context**, so a base path the host set survives; Symfony rebuilds the context from the request.
- **PSR-15 is an optional edge**, not the kernel: `Psr15RequestHandler` adapts the Symfony kernel to `RequestHandlerInterface` for an embedder that needs it.

## Routing

`#[Route]` is Symfony's attribute, read by Symfony's `AttributeClassLoader` through `RouteLoader`, and every argument applies: `methods`, `requirements`, `defaults`, `host`, `schemes`, `condition`, `options`, `utf8`, `priority`, `alias`, a localized path and `env`. Class-level prefixes, generated route names, optional placeholders and invokable controllers follow Symfony's rules. Matching is Symfony's `RedirectableUrlMatcher`: 404, 405 with `Allow`, `HEAD` served by a `GET` route, the trailing-slash and `https` redirects.

**Routes are collected at warm-up**, as in Symfony: the collection is built when the router is built, from `RouteLoaderInterface` and the host adapter's loaders, and the matcher is built from it. Symfony dumps a compiled matcher into the cache; this kernel rebuilds it on every request, and a `2.x` MINOR may dump it too without that being a break. As in Symfony, that means a route added to the live collection after the router is built is not supported, and `kernel.debug` rebuilds the router so a changed route source is seen on the next request. See [Route sources](../API-STABILITY.md#route-sources).

**A `condition` does not protect a route.** It chooses the route, so it runs before the access check, for a caller that nobody has checked yet. It must not read data of a person nor change anything. To protect a route, use `#[Auth]`.

Differences, all three deliberate and all stated in [Route attributes](../API-STABILITY.md#route-attributes):

- **A route with a `condition` fails when the routes load** if `symfony/expression-language` is missing, instead of on the first request that reaches the matcher.
- **Four Symfony route attributes are refused** at load time with a `LogicException`: `#[RateLimit]`, `#[Serialize]`, `#[IsSignatureValid]` and `#[Lock]`. This kernel registers no listener for them, so keeping them would do nothing silently. Write the rule as a route middleware (`#[Middleware]`).
- **The loader registers no controller.** A routed controller must already be a service tagged `controller.service_arguments`; a class that is not one is refused with a `LogicException` that names it. Symfony's full-stack framework would register it for you.

## Controllers and argument resolution

Arguments are resolved by Symfony's `ArgumentResolver`, with Symfony's resolvers: `#[MapRequestPayload]`, `#[MapQueryString]`, `#[MapUploadedFile]`, `#[MapQueryParameter]`, the `Request`, the session, a `DateTimeInterface` parameter and the route parameters. `AbstractController` keeps the signature and the behaviour of Symfony's helpers it shares a name with: `redirect()`, `redirectToRoute()`, `generateUrl()`, `createNotFoundException()`, `ServiceSubscriberInterface` and `setContainer()`.

Differences:

- **Access is declarative and runs first.** `#[Auth]` is checked on `kernel.controller` before any argument is resolved (FW-020). There is no `#[IsGranted]` and no security voter system.
- **A few helpers are the framework's own**, with their own names, so they can never be confused with Symfony's: `jsonResponse()`, `flash()` and `redirectBack()`.
- **The date input rule is the framework's**, not Symfony's fall-through to PHP's parser. It is one rule, with its exceptions, in [Request input and forms](../API-STABILITY.md#request-input-and-forms).

## Validation and error responses

Validation is Symfony's `ValidatorInterface`, one instance from the container, for forms, form requests and mapped DTOs; the constraints are Symfony's constraints. Status and logging of a failure are Symfony's `ErrorListener`, and `#[WithHttpStatus]` and `#[WithLogLevel]` are honoured.

Differences:

- **The default error body is an envelope, not problem details.** A JSON error is `{success: false, error, message}`, with `errors` added on a 422, where Symfony's `ErrorListener` plus `ProblemNormalizer` would write RFC 9457. A client that asks for it still gets RFC 9457: a request whose `Accept` lists `application/problem+json` gets the problem document, violations included. Both are in [Error responses](../API-STABILITY.md#error-responses).
- **A failed validation has three answers, by client.** A browser request with a session and no JSON expectation gets the errors flashed and a **303 back to the `Referer`** (the post-redirect-get loop an Inertia form reads as `useForm().errors`); a JSON client gets the 422 envelope; a problem-details client gets RFC 9457. Symfony answers 422 to everybody.
- **A field error is keyed by the wire name**, snake_case, with dot notation for nested paths, instead of Symfony's property path.
- **A type error names the type.** A value that cannot be denormalized carries Symfony's `{{ type }}` parameter through to the message, so the 422 says which type was expected. No posted value ever travels in a message or its parameters, which is why the input is masked rather than echoed the way Symfony's default messages can.

## Forms

**The form engine is not Symfony Form.** It is schema-first (FW-003): a form declares fields as data, the server validates them with Symfony constraints, and `middag-io/ui` carries the schema to the client. There is no `FormType`, no `FormBuilderInterface`, no form theme and no `handleRequest()`.

Where a reader would expect Symfony Form behaviour, the differences that matter are:

- **An undeclared field is dropped, not refused.** Symfony Form with `allow_extra_fields: false` raises `ExtraFieldsException`; here an extra key in the post is ignored in silence, and there is no option that turns it into an error.
- **A choice is checked only when its options are static.** Options from a loader are not checked against the submission, where Symfony's `ChoiceType` always checks.
- **A required checkbox must be checked**, because `required` is Symfony's `NotBlank` and `NotBlank` refuses `false` — the "accept the terms" field, not "send true or false".
- **Date bounds are server-only.** `min_date` and `max_date` are enforced on the server and never emitted as hints, although the ui itself does carry date hints.

Each of these is stated in [Request input and forms](../API-STABILITY.md#request-input-and-forms).

## Session, flash and CSRF

`Symfony\Component\HttpFoundation`'s session is the session, with Symfony's `AbstractSessionListener` cache-control rules and a save listener that runs after every other response listener. `FlashBag` is Symfony's: `add()` appends, `peek()` does not consume, and `AutoExpireFlashBag::class` is accepted for one-request messages. CSRF is `symfony/security-csrf`, with the same-origin check of Symfony's `SameOriginCsrfTokenManager`.

Differences:

- **CSRF is on by default** for an authenticated composition, per route, with `#[Csrf(disabled: true)]` as the opt-out — Symfony leaves CSRF to the form or the firewall.
- **The token is shared with the page** as the Inertia prop `csrfToken` and as the `XSRF-TOKEN` cookie, so a JavaScript client sends it back without a hidden input.
- **Validation errors are not flash messages.** They travel in their own session attribute through `FlashedErrors`, so a flash message and a field error never mix.

## Security

`symfony/password-hasher` is the hasher port, with `UnicodePasswordHasher` as the default, which puts the password in Unicode NFC and passes it to Symfony's `NativePasswordHasher`, and `symfony/security-csrf` is the CSRF implementation.

Differences:

- **There is no SecurityBundle**: no firewall, no authenticator chain, no voters, no `security.yaml`. Authentication is an `AuthenticatorInterface` the host implements, and authorization is `#[Auth]` with a `CapabilityRequirement` the host resolves — because the host, not the framework, owns the user.
- **The password limit is enforced before the hasher.** A password over the hasher's 4096-byte limit is a 422 on the field, counted in bytes, instead of the exception Symfony's hasher throws (FW-023).

## Messenger and the scheduler

`symfony/messenger` is the bus, assembled with the service ids and argument order of `FrameworkBundle`, so Symfony's own console commands run unchanged: `messenger:consume`, `messenger:stats`, `messenger:setup-transports`, `messenger:stop-workers`, the `messenger:failed:*` family and `debug:scheduler`. `#[AsMessageHandler]`, `#[AsMessage(transport:)]`, Symfony's retry strategy and the failure transport keep their meaning, and `symfony/scheduler` is Symfony's.

Differences:

- **A message with no route is handled inline**, synchronously, instead of needing an explicit `sync://` route.
- **The default is `sync`**, so a project runs with no broker at all; `in-memory://` is Symfony's own `InMemoryTransport`, unchanged, and is refused in `prod`. A `doctrine://` factory over the container's connection ships with the framework.
- **There is no shadow bus**: the framework adds no worker, retry or envelope types of its own.
- **A failed message does not carry the text of its exception.** Symfony writes the text in the queue row, and `messenger:failed:show` prints it. Here the row keeps the class and the code of the exception and a fixed message with a reference, and the text goes to the log under that reference, with the known secrets removed: a queue row is read by more people, and kept for longer, than a log. See [Reading a failure](worker.md#reading-a-failure).

## Infrastructure services

Each of these is a Symfony contract, with Symfony's own implementation as the default and a conformance kit a host adapter runs to prove its own: `MailerInterface` and `symfony/mime` for mail, `HttpClientInterface` for the HTTP client, PSR-16 and the Symfony cache contracts for the cache, and `Symfony\Contracts\Translation\TranslatorInterface` for translation.

Differences:

- **The HTTP client refuses private networks by default.** `GuardedHttpClient` resolves the address, pins the one it checked for every hop and refuses a private or loopback target unless the project allows it — a hardening default Symfony's client does not have.
- **The translator is asked whether it knows a key.** `TranslationProbeInterface::has()` exists so a message falls back to its English default instead of rendering a raw key, which Symfony's translator would do.
- **Mail has no transport DSN zoo by default**: the composition starts at `null://null`, and a host adapter maps the port onto the host's own sender.

## What the framework does not bring

These are `FrameworkBundle` features that are deliberately absent, not missing work:

| Not here | Why, and what to use |
|---|---|
| Bundles and `config/packages` | Composition is modules plus `config/services.php` (FW-022). |
| SecurityBundle (firewalls, voters, `security.yaml`) | The host owns the user; `#[Auth]` and `AuthenticatorInterface` take its place (FW-020). |
| Symfony Form and form themes | Forms are declared as data and rendered by `middag-io/ui` (FW-003, FW-004). |
| Twig and templating | Rendering is Inertia or the host's own (FW-005). |
| Doctrine ORM | Persistence is the `Model` active record and the query builder (FW-013), over `ConnectionAdapterInterface`. |
| `symfony/console` as the entry point | The console exists on the standalone composition only; a host runs its own CLI. |
| The profiler and the web debug toolbar | `ProfileCollectorInterface` is the sink; a host plugs its own. |
| `#[RateLimit]`, `#[Serialize]`, `#[IsSignatureValid]`, `#[Lock]` | Refused at load time; use `#[Middleware]`. |

## Where to check a claim

Every statement on this page is in `API-STABILITY.md` with its detail, and most are covered by a test. The decision behind an area is in its record under [`decisions/`](decisions/): FW-001 (HTTP kernel), FW-002 (routing and authorization), FW-003 and FW-004 (forms), FW-007 (events and hooks), FW-008 (bus and scheduler), FW-019 (argument resolution and input), FW-020 (access), FW-021 (session, flash and CSRF), FW-022 (container and discovery), FW-023 (infrastructure services) and FW-025 (the standalone composition).
