---
title: 'Access and security invariant'
status: accepted
date: 2026-12-04
last-updated: 2026-12-29
lang: en
domains: [framework, http, security]
deciders: [leadership]
decision: 'One function decides login, then capability, then CSRF, for every route on every target, with CSRF part of the gate and active whenever an authenticator or a session is bound; a listener on kernel.controller runs it before route middleware and argument resolution; with an authenticator bound an undeclared route requires login, a declaration whose port is missing fails the boot and fails closed at runtime, and the user id is int|string through Http and Bus.'
related: [FW-001, FW-002, FW-010, FW-014, FW-018, FW-019, FW-021, FW-022, FW-024, FW-025]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/attribute-routing-and-auth-model.md]
---

# FW-020: Access and security invariant

## Context

Every component on the framework (the standalone runtime, a Moodle plugin, a WordPress plugin) must give one guarantee: **no action runs before its login, capability and CSRF requirements were decided, in that order, by one piece of code.** Six defects break that guarantee when access is spread over several places:

- **The login guard opens when it cannot find its authenticator.** It asks the container whether an authenticator exists and, when the answer is no, lets the route through. With private services (FW-022), an authenticator that nothing injects is dropped by the container, so the answer is silently no, and a protected route is open.
- **A declared capability can go unapplied.** The framework's controller base accepts a capability requirement and does nothing with it. A user who is logged in reaches the action.
- **Three places decide access.** The framework kernel, the host controller bases (`setRequireLogin()`, `setRequireCapabilities()`) and the WordPress REST permission callback each apply their own subset, in their own order. They drift.
- **`#[Auth]` cannot be repeated.** Two declarations on one target raise a PHP `Error`, and the request ends in a 500, although declarations on different levels already combine.
- **The user id is an integer in the Http and Bus chain.** A standalone application with UUID or ULID users cannot log in. Changing only the types is worse: the command serializer casts the id back with `(int)`, so a UUID crossing a transport becomes `0` or its numeric prefix, and the command runs as another user, or as nobody.
- **The refusal and the redirects are incomplete.** A 401 carries no `WWW-Authenticate` header. The login redirect ignores the base path of a multi-plugin entry point and forgets the page the user asked for. `redirectBack()` follows any `Referer`, so it is an open redirect.

The decision below fixes where access is decided (one function, one listener), what an undeclared route means, what happens when a port is missing, and how the user id travels.

## Decision

### The invariant

1. **One function decides.** `Middag\Framework\Http\Security\AccessGate::decide()` returns the outcome of three checks in a fixed order: login, then capability, then CSRF. The first check that fails ends the decision. An anonymous caller therefore gets "login required", never a capability or CSRF error.
2. **Every target calls that function.** The standalone kernel, the Moodle kernel and the WordPress REST permission callback all call `AccessGate::decide()` with requirements from `AccessRequirementReader`. No target re-implements a check, and no controller method carries one. The one host check that no generic port can express, Moodle's course and enrolment check, runs in `MoodleControllerInterface::preHandle()` after the gate and before argument resolution (see Controller lifecycle).
3. **Nothing is skipped silently.** A declaration whose port is missing fails the boot. What the boot cannot see fails closed at runtime.

### Access default

The default is one value, `Middag\Framework\Http\Security\AccessDefault` (`RequireLogin` or `Public`), and it must agree with the authenticator:

| Authenticator | `AccessDefault` | Route without `#[Auth]` | `#[Auth]` (login) | `#[Auth(login: false)]` in the concrete controller body |
|---|---|---|---|---|
| Bound | `RequireLogin` | Login required (source `Undeclared`) | Login required, plus capabilities | Public |
| Not bound | `Public` | Public | Boot failure; runtime answer 401 | Public |

- Any other pair fails the boot: `Public` with an authenticator would leave every forgotten route open, and `RequireLogin` without one cannot be enforced. The framework's default wiring derives the value from the authenticator, so a host adapter gets `RequireLogin`. The standalone composition states it explicitly (FW-025), and the boot check refuses a pair that disagrees. The `AccessGate` constructor refuses it too, with a `LogicException`, so a gate assembled by hand cannot hold a disagreeing pair.
- An opt-out counts only where the path rules allow it: in the body of the concrete controller class, on the class or on a method that class itself declares (on the executed method it wins outright; on the class it wins only when no declaration of the action protects it). An opt-out on an ancestor, in a trait or on an inherited method is ignored. `#[Auth]` on an interface is refused with a `LogicException`.
- A route that is public by opt-out is checked for neither login nor capability. CSRF still applies to it unless the route opts out with `#[Csrf(disabled: true)]` (FW-021).

### Ports

The listener calls two ports that the host implements. The standalone runtime uses the framework's own.

```php
interface AuthenticatorInterface
{
    public function login(int|string $userId, array $attributes = []): void;
    public function logout(): void;
    public function endAllSessions(int|string $userId, bool $keepCurrent = false): void; // amendment of 2026-12-28
    public function check(): bool;          // true only for a real principal
    public function id(): int|string|null;  // an adapter may narrow the return to ?int
    public function user(): ?array;
    public function loginPath(): string;
}

interface CapabilityCheckerInterface
{
    // Checks the current user. The adapter resolves the scope with
    // $requirement->scope($definition) (FW-018) and denies when it is null.
    public function isGranted(CapabilityRequirement $requirement): bool;
}

interface DeclaresCapabilitiesInterface     // optional, beside the checker (amendment of 2026-12-28)
{
    public function declares(string $capability): bool;
}
```

- `check()` is true only for a real principal. A host's anonymous or guest user is not authenticated (the Moodle guest user is not).
- The standalone runtime ships both ports. `SessionAuthenticator(SessionInterface $session, ClearableTokenStorageInterface $csrfStorage, string $loginPath = '/login', ?RequestStack $requestStack = null)` keeps the id in the Symfony session. With the request stack (the composition autowires it), `id()` and `user()` never start a session: they answer `null` while the session is not started and the main request carries no cookie of it, or when there is no request (FW-008, "Who stamps the user context"); an error of the storage of an existing session propagates. `login()` runs `$session->migrate(true)` then `$csrfStorage->clear()`, and `logout()` runs `$session->invalidate()` then `$csrfStorage->clear()` (FW-021). `SessionCapabilityChecker(AuthenticatorInterface $authenticator, CapabilitySourceInterface $source, ?RequestStack $requestStack = null)` grants a requirement only when the user is authenticated, the requirement has a key, its scope resolves to `system`/`0`, and the key is in the list that the source gives (amendment of 2026-12-28; it was the list `attributes['capabilities']` that `login()` stored). It denies everything it cannot evaluate: a requirement with only a definition class, a scope on another level, a `null` scope.
- **Ending every session of a person (amendment of 2026-12-28).** From the next request on, `endAllSessions()` leaves no earlier session of that person accepted and changes nobody else's. `keepCurrent` keeps the session that asks, and counts only for the person of the request. A host uses its own means. An authenticator that cannot end sessions throws, and never returns as if it had. `SessionAuthenticator` takes a fifth argument, `?SessionGenerationStoreInterface $generations = null`: each person has a number, the login copies it into the session, and ending adds one, so nothing depends on listing the sessions, on their storage or on a clock. The session that stays keeps the number `advance()` returned; if that number jumped more than one, another call had already ended this session, and it ends too. A refused session is invalidated whole, whether `user()`, `id()` or `check()` asked. The number is read once per main request, an unreadable one propagates its error, and a session with no number counts as 0. With no store, `endAllSessions()` throws a `LogicException` that names the port. `Http\Session\DatabaseSessionGenerationStore` keeps the numbers in the application's database. The composition does not bind it, because it cannot know at compile time that the table exists.
- **The end of a session (amendment of 2026-12-28).** A session of `SessionAuthenticator` ends a fixed time after the login, even in use. `login()` writes the time of the login into the session, and the place that refuses an earlier generation refuses a session whose time is over, whole. The class takes two more arguments, `?ClockInterface $clock = null` (PSR-20) and `int $lifetime = 43200` (seconds); in the standalone composition the time is the `sessionLifetime` option (FW-025). A session with no login time comes from a version that did not write one, and is refused: its age is unknown, and counting from the first request after the update would give an old session more time than a new one. The login that follows in the same session writes a new time; `endAllSessions()` with `keepCurrent` does not move it. A host ends its own sessions, and nothing changes there.
- **The capabilities come from a source, on each request (amendment of 2026-12-28).** The list that `login()` copied into the session kept a capability that was taken away until the session ended. `CapabilitySourceInterface::capabilitiesOf(int|string $userId): list<string>` is bound by the application, over its own store. The session checker reads it once per main request, and never reads the list of the session, which stays readable through `user()` as data for the screen. An error of the source propagates to the gate, which logs it and refuses; no earlier answer is used. The library has no default, because only the application knows where its capabilities are.
- **A checker may say which capabilities exist (amendment of 2026-12-28).** `CapabilityCheckerInterface` answers only about a user, so nothing could tell, at the start, a key that nobody declares from one that the user does not have. A checker that knows also implements `DeclaresCapabilitiesInterface`. The interface is optional: without it an unknown key is refused when somebody asks for it, as before. `declares()` needs no request and no user. On a host a capability can belong to another plugin, so in doubt it answers `true`; only a key that certainly does not exist answers `false`.
- A non-session credential, such as an API token, is a matter for `check()` of the adapter's authenticator. The framework needs no "this route skips its own authentication" signal: the opt-out is read once, by the gate.
- A port reaches its consumer by constructor injection. Nothing in the access path calls `has()` or `get()` on a container (FW-022).
- The optional services (exception renderer, logger, translator, flash bag) also arrive as constructor arguments, wired with `NULL_ON_INVALID_REFERENCE` (FW-022). A missing one changes how a failure is presented, never whether access is granted. A `#[Middleware]` class that cannot be resolved fails at boot with a `LogicException` that names the route and the class (FW-002, FW-001).

### The `#[Auth]` attribute

```php
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION | Attribute::IS_REPEATABLE)]
final readonly class Auth { /* constructor unchanged */ }
```

- `#[Auth]` is repeatable, as `#[IsGranted]` is. `TARGET_FUNCTION` lets a closure carry its own declaration.
- Declarations are **joined, never overridden**. Login is required if any declaration requires it. Capability requirements are the union of all declarations, and **every one must be granted** (AND). A nearer declaration never erases an ancestor's requirement.
- An opt-out never sits next to a protection. `#[Auth(login: false)]` with a capability or a requirement is refused by the attribute's constructor, and an opt-out next to a protecting `#[Auth]` on the same target (a method, a class, a closure), on any target of the path, is refused by the reader. Both are a `LogicException`: an opt-out that would silently drop a capability is a configuration error.
- The declarations come from the whole path of the action: the executed method and its prototypes (the same method on each ancestor and in each trait, aliases included), the concrete class, its ancestors, and the traits of all of them, nested traits included. PHP does not inherit attributes, and Symfony's own `ControllerEvent::getAttributes()` reads only the class and the method, so the framework reads the path itself.
- The join de-duplicates and keeps the declaration scope of each requirement as FW-018 fixes.

### The requirement reader

`Middag\Framework\Http\Security\AccessRequirementReader` is a final service that holds the path rules above. It is the only code that reads `#[Auth]`.

```php
final class AccessRequirementReader
{
    public function forCallable(callable $controller, ?\ReflectionFunctionAbstract $reflector = null): AccessRequirements;
    public function forAction(object|string $controller, string $method): AccessRequirements;
}

final readonly class AccessRequirements
{
    public function __construct(
        public bool $login,                       // after the join
        public array $requirements,               // list<CapabilityRequirement>, with declaration scopes
        public AccessSource $source,              // Declared | OptOut | Undeclared
        public bool $csrfExempt,                  // from #[Csrf(disabled: true)] (FW-021)
        public string $csrfTokenId,               // from #[Csrf(id: ...)], else the component's default id (FW-021); never empty
    ) {}

    public static function undeclared(string $csrfTokenId): self;
    public static function optOut(string $csrfTokenId): self;
}
```

- The CSRF token id has no default. A caller that builds requirements by hand, such as an adapter answering a request no route matched, passes the component's id from `AccessRequirementReader::defaultCsrfTokenId()`. A fixed default made such a request check another token than the component's matched routes, so a refusal (403) against a miss (404) told which routes exist.

- Any callable the route resolves is read: a controller action, an invokable, a first-class callable, `Closure::fromCallable()` and an anonymous closure. A callable of a controller action is read as that action. A first-class callable or `Closure::fromCallable()` of a static action is read through the class it was called on (`getClosureCalledClass()`), so an action a child class inherits reads that child's declarations, exactly as the array form `[Child::class, 'action']` does. An anonymous closure is read from its own attributes only, so it requires login under the default and is made public with `#[Auth(login: false)]` on the closure. A handler that is not a controller is read the same way: nothing is forwarded to a controller, so no handler class needs an interface to be gated.
- The reader also reads `#[Csrf]` (FW-021) into `csrfExempt` and `csrfTokenId`. The token id is read class first, method last, and the method wins. `#[Csrf(disabled: true)]` follows the path rule of `#[Auth(login: false)]`: it counts only in the body of the concrete controller class, on the class or on a method that class itself declares, or on the closure itself. An opt-out on an ancestor, in a trait or on an inherited method is ignored, so a descendant keeps its check.
- The WordPress REST kernel and any Moodle entry that runs outside the HTTP kernel call the reader themselves, so their requirements carry the same declaration scopes as the standalone ones.

### The decision function

```php
final readonly class AccessGate
{
    public function __construct(
        private ?AuthenticatorInterface $authenticator,
        private ?CapabilityCheckerInterface $capabilities,
        private ?CsrfTokenVerifierInterface $csrf,   // the verification port of FW-021
        private AccessDefault $default,
        private bool $sessionBound = false,   // true when the composition owns a session
        private ?LoggerInterface $logger = null,
    ) {}

    public function decide(AccessRequirements $requirements, Request $request): AccessOutcome;

    /** The one condition under which the CSRF step exists: an authenticator or a session is bound. */
    public static function csrfApplies(bool $authenticatorBound, bool $sessionBound): bool;
}

enum AccessOutcome { case Granted; case LoginRequired; case CapabilityDenied; case CsrfRejected; }
```

The order inside `decide()`:

1. **Login.** Login is needed when `$requirements->login` is true, or when `source` is `Undeclared` and the default is `RequireLogin`. If login is needed and the authenticator is missing or `check()` is false, the outcome is `LoginRequired`. A missing authenticator never grants.
2. **Capability.** When the checker implements `DeclaresCapabilitiesInterface`, a key that it does not declare gives `CapabilityDenied`, with a `warning` in the log that names the key and the path (amendment of 2026-12-28). Every other requirement is passed to `isGranted()`. The first refusal gives `CapabilityDenied`. A missing checker, with requirements declared, gives `CapabilityDenied`.
3. **CSRF.** CSRF is part of the access gate, and it is active whenever an authenticator or a session is bound: the step runs when `AccessGate::csrfApplies($this->authenticator !== null, $this->sessionBound)` is true and the route is not `csrfExempt`. The gate calls `$csrf->isRequestValid($request, $requirements->csrfTokenId)`, which answers `true` for safe methods (FW-021). A `false` gives `CsrfRejected`.
   - **A missing verifier never opens the gate.** With an authenticator or a session bound and `$csrf` null, a method that FW-021 does not count as safe gives `CsrfRejected`, and the gate logs at `critical` that the route needs a CSRF check and no verifier is bound. A safe method passes. The boot check below refuses this pair, and this rule covers a gate that was assembled by hand (the WordPress REST callback, a Moodle entry outside the kernel).
   - **A session is enough.** In the standalone composition CSRF protection is on whenever there is a session, with or without a login or an authenticator. The composition always owns a session and `RouteAccessListener` runs after the session listener (FW-021), so `csrfApplies()` is true with `NoAuthenticator::None` too. An unsafe method (POST, PUT, PATCH, DELETE) on a request that has a session must carry a valid token, or the request gets 403 with the code `csrf_token_mismatch`. A request that arrives with no session cookie has an empty session, holds no token that could validate, and is refused the same way. The step is skipped only for a gate that has neither an authenticator nor a session, which no framework composition builds.
   - **Hosts keep their rule.** Moodle and WordPress bind an authenticator and their own verifier (the sesskey, the nonce), so their CSRF behaviour is the one FW-021 describes for them.
4. Otherwise `Granted`.

The check order is a property of this function only. The kit below tests it.

**Where the CSRF condition lives.** `AccessGate::csrfApplies()` is the only code that says whether the CSRF step applies. `decide()`, the verifier check of `AccessConfigurationPass`, the registration of `CsrfTokenShareListener` (FW-021) and the composition's choice to bind a verifier (FW-025) all call it, and none restates the condition. A change to when CSRF applies is a change to this one method.

### Listener on `kernel.controller`

`Middag\Framework\Http\EventListener\RouteAccessListener` is an event subscriber on `KernelEvents::CONTROLLER` at **priority 128**.

```php
public function __construct(
    private readonly AccessGate $gate,
    private readonly AccessRequirementReader $reader,
    private readonly ?AuthenticatorInterface $authenticator,
    private readonly string $challenge = 'Session',
    private readonly ?LoggerInterface $logger = null,
) {}
```

The ports arrive as constructor arguments, wired with `new Reference($id, ContainerInterface::NULL_ON_INVALID_REFERENCE)`. A service that is used this way is not removed by the container, so the authenticator is never "missing by accident".

**Order of one request.** The order is fixed by the kernel and by listener priorities, not by code that calls the next step:

| Step | Where | Priority |
|---|---|---|
| 1. Access gate (login, capability, CSRF) | `kernel.controller` | 128 |
| 2. Route middleware, refusal phase (FW-001) | `kernel.controller` | 64 |
| 3. Controller lifecycle, `setRequest()` (FW-001); on Moodle also `preHandle()` (FW-014) | `kernel.controller` | 40 |
| 4. Argument resolution (FW-019) | after `kernel.controller`, inside the kernel | n/a |
| 5. Action | | |
| 6. Route middleware, response phase | `kernel.response` | 64 (FW-001) |

The CSRF token is shared with the page by `CsrfTokenShareListener` at priority 118, after the gate accepted the request (FW-021). It decides nothing.

A request that is refused at step 1 never reaches middleware, the controller lifecycle, argument coercion, DTO validation or the action: the kernel still asks the resolver for arguments, but it asks it about the refusal closure. An anonymous caller gets 401, not 422. The gate also applies to sub-requests.

**Refusal.** A listener on `kernel.controller` cannot return a response. FW-001 gives the two ways to refuse, and the listener uses both:

- It **throws** an `HttpExceptionInterface`, which the exception listener renders (FW-010). The kernel catches it around the whole request.
- It calls `Middag\Framework\Http\EventListener\RefuseController::apply($event, $response)` (FW-001). That replaces the controller with a closure that returns the response, so the argument resolver reads a closure with no parameters and the arguments of the original action are never resolved. It also calls `stopPropagation()`, so the later `kernel.controller` listeners (route middleware, the lifecycle listener) do not run. No attributes are passed, so a later attribute listener (a cache header, say) sees none.

| Outcome | Inertia request | Request that expects JSON | Browser request |
|---|---|---|---|
| `LoginRequired` | `RefuseController`: 409 with `X-Inertia-Location` set to the login URL | Throw `MiddagAuthenticationException` (401 with `WWW-Authenticate`) | `RefuseController`: 303 to the login URL, and save the target path |
| `LoginRequired` with no authenticator bound | Throw `MiddagAuthenticationException` (401) for every client, never a redirect; log at `critical` that the route needs login and no authenticator is bound | | |
| `CapabilityDenied` | Throw `MiddagAuthorizationException` (403, code `forbidden`) | same | same |
| `CsrfRejected` | Throw `MiddagCsrfTokenMismatchException` (403, code `csrf_token_mismatch`) | same | same |

A request **expects JSON** when it is not an Inertia request and any of these holds: `isXmlHttpRequest()`, the body is JSON (`Content-Type`), the `Accept` lists `application/problem+json`, `getPreferredFormat(null)` is `json` or a format built on it (`jsonld`, `jsonapi`, `problem`), or the route default `_format` is `json` (amendment of 2026-12-28: before, a program that sent JSON or asked for `application/problem+json` was taken for a browser and received the redirect to the login page). One function, `Middag\Framework\Http\Request\ExpectsJson::check(Request $request): bool`, decides it. The exception renderer (FW-010) calls the same function, and no other code in the framework detects JSON. `AbstractApiController` answers JSON on every request, whatever the function says (FW-010).

### 401 and `WWW-Authenticate`

- `MiddagAuthenticationException` takes the challenge in its constructor and returns it from `getHeaders()` as `['WWW-Authenticate' => $challenge]`. It reaches the response through `HttpExceptionInterface` (FW-010).
- The default challenge is `Session`, the listener's constructor argument `$challenge`. A composition that authenticates by token passes its own scheme (`Bearer realm="api"`). RFC 9110 requires a challenge on every 401, and Symfony's `UnauthorizedHttpException` requires one in its constructor.

### Login redirect and target path

- The login URL is built from `AuthenticatorInterface::loginPath()`. A path that starts with `/` is relative to the application entry point, so the listener prefixes `$request->getBaseUrl()`. A redirect from `/plugin/index.php/orders` therefore stays under `/plugin/index.php`. A value with a scheme and a host (a Moodle login page) is used as given.
- The status is **303**, so the client re-reads the login page with GET whatever the original method was.
- `Middag\Framework\Http\Security\TargetPath` keeps the page the user asked for, in the session, under one key:

```php
final class TargetPath
{
    public static function save(SessionInterface $session, Request $request): void;
    public static function peek(SessionInterface $session): ?string;
    public static function pull(SessionInterface $session, string $default = '/'): string;
}
```

- `save()` runs for a safe method that is not an XML HTTP request (an Inertia visit is saved: its URL is the page URL), and only when the request has a session. It stores `getRequestUri()`, the path and query without host.
- `pull()` removes the value and returns it only when it is a path that starts with a single `/` (not `//`, no `\`, no control character, and since the amendment of 2026-12-29 no segment `.` or `..` and at most 2,048 bytes). Anything else gives `$default`. The login controller of an application ends with `redirect(TargetPath::pull($session))`.
- Login and logout rotate the session and the CSRF token in `SessionAuthenticator` (see Ports and FW-021).

### `redirectBack()`

`AbstractController::redirectBack(int $status = 303, string $fallback = '/')` (a `protected` method of the controller base, FW-022) redirects to the `Referer` only when the `Referer` is absolute and has the same scheme, host and port as the current request (host and port as `Request` reports them, so trusted hosts apply). The path and query are then taken from the `Referer`, and that value always goes through the path rule of `TargetPath::pull()`: a single leading `/`, no `//`, no `\`, no control character. A path that fails the rule, a relative `Referer`, a foreign host and a missing `Referer` all go to `$fallback`. The redirect uses the path and query of the `Referer`, never its host.

The 303 that follows a failed validation (FW-019) calls `redirectBack()`, so it applies the same rule.

### Configuration failures

- **Boot.** `Middag\Framework\Http\DependencyInjection\AccessConfigurationPass`, registered by `KernelPasses::register()` (FW-022), reads every service tagged `controller.service_arguments` with `AccessRequirementReader::forAction()` for each public method. It throws a `LogicException` that names the controller, the action and the missing port when:
  - a declaration needs login and no `AuthenticatorInterface` definition or alias exists;
  - a declaration carries a capability or requirement and no `CapabilityCheckerInterface` exists;
  - a declaration carries a capability or requirement, the checker is the `SessionCapabilityChecker` and it has no `CapabilitySourceInterface` (amendment of 2026-12-28). With no such declaration nothing fails, and the gate goes without a checker;
  - `AccessGate::csrfApplies()` is true for the bound authenticator and session and no `CsrfTokenVerifierInterface` exists;
  - the `AccessDefault` and the authenticator disagree (`Public` with an authenticator, or `RequireLogin` without one).

  The verifier condition is the `AccessGate::csrfApplies()` of the gate, so the pass and the gate never disagree. The pass is added with `PassConfig::TYPE_BEFORE_OPTIMIZATION` at the default priority 0, after the autoconfiguration passes (priority 100) that tag the controllers, and before `RemoveUnusedDefinitionsPass` (a removing pass), so it sees definitions that nothing has injected yet.
- **Start, outside production (amendment of 2026-12-28).** In the `dev` and `test` environments (`kernel.environment`, else `Environment::getEnvironment()`), a route whose capability the checker does not declare stops the start with a `LogicException` that names every such route and its key. The pass collects what the actions require, and the check runs when the HTTP kernel service is built: the checker can be asked only once the container is compiled, this holds for every host and for a dumped container, and it needs no request. A checker that does not implement `DeclaresCapabilitiesInterface` is not built for it. A requirement that names only a definition class is not checked, because its key is known only to the checker of the host. In production nothing stops: only that page is refused.
- **Runtime.** The pass cannot see closures or routes added after the compile. A gate assembled by hand refuses a disagreeing default in its constructor, and for the ports the gate and the listener cover what the boot cannot see: a missing authenticator gives `LoginRequired` and a 401 with a `critical` log; a missing checker gives `CapabilityDenied`; a missing verifier next to an authenticator or a session gives `CsrfRejected` for an unsafe method, with a `critical` log. No path ends in `Granted` because a port is absent.

### Threat model

The code of a component and its compiler passes are trusted. A plugin or an application runs in the same PHP process as the framework: it can call any host function, read any service of its own container and bypass the gate in plain PHP, so no container check can stop a hostile component. The checks that run at the compile or after it, `AccessConfigurationPass` above and, on the standalone composition, `Middag\Framework\Runtime\Container\GuaranteesPass` (FW-025, Guarantees pass), which checks the guaranteed listeners, the CSRF entries and the chains of the guarded HTTP client and the redacting logger, and `ReservedListenerPriorityPass`, which keeps listeners outside `Middag\Framework\` below the framework's range of `kernel.controller` (FW-001), protect the access wiring against a configuration error and against a third-party or accidental pass that would weaken it in silence. They are not a defence against the component itself.

The security boundary is untrusted input: the request (path, query, body, headers, cookies, uploaded files), the values bound into SQL, the URLs and headers of outgoing HTTP calls, and the payloads read from the queue. The framework validates, escapes, binds or refuses that input before it reaches the component's code, and the guarantees in `API-STABILITY.md` ("Security defaults") name the test of each defence. The WordPress adapter states the same model for its post-compile check (`middag-php-wordpress:WP-008`), and the Moodle adapter cites this section.

### The user id is `int|string`

| Piece | Type |
|---|---|
| `AuthenticatorInterface::login()` | `int\|string $userId` |
| `AuthenticatorInterface::id()` | `int\|string\|null` |
| `UserContextResolverInterface::getCurrentUserId()` | `int\|string\|null` |
| `UserContextStamp` | `final readonly`, carries `int\|string\|null` |
| `CommandSerializer` | encodes the id as it is, decodes it without a cast |

- Only a **return type** narrows by covariance. An adapter whose ids are integers declares `id(): ?int` and `getCurrentUserId(): ?int`. A **parameter** type cannot narrow (it is contravariant), so `login()` takes `int|string` in every implementation.
- `UserContextStamp` is a final class, so adapters cannot narrow it. Every consumer of the stamp receives `int|string|null` and converts it if it needs an integer. The constructor refuses an empty string with an `InvalidArgumentException`.
- `CommandSerializer` writes the id to JSON as it is. When it reads a stamp it accepts `null`, an integer or a non-empty string, keeps the type it read, and throws `MiddagInfrastructureException` for anything else (a float, a boolean, an array, an empty string). A numeric string stays a string. The serializer never casts, so a UUID cannot turn into `0` and a command cannot run as the wrong user.

### Route access report

`Middag\Framework\Http\Security\RouteAccessReport::fromRoutes(RouteCollection $routes, AccessRequirementReader $reader, bool $authenticatorBound, bool $sessionBound): list<RouteAccessRow>` returns, for each route: name, path, methods, action, effective access (`public`, `login`, `login+capability`), source (`declared`, `opt-out`, `default`), capability keys and the `csrf` state (`checked`, `exempt`, or `none` when `AccessGate::csrfApplies()` is false).

The command `middag:routes:access` (`#[AsCommand]`, registered when `symfony/console` is present) prints the report:

- `--format=table|json` (default `table`). The JSON is stable, for a diff in CI.
- `--changed` lists only the routes whose access changes because an authenticator is bound: every route with source `default`, which is public without an authenticator and login-required with one.
- `--strict` makes the exit status 1 when the list from `--changed` is not empty. A component runs it in CI to require an explicit `#[Auth]` or `#[Auth(login: false)]` on every route. It also prints every route whose `csrf` state is `exempt`, so a review sees each opt-out of `#[Csrf(disabled: true)]`.

A host without Symfony Console calls `RouteAccessReport` directly.

### Conformance kit

`Middag\Framework\Http\Security\Conformance\AccessConformanceTestCase` is an **abstract class in the autoloaded `src/` tree**, not in `autoload-dev`, so a host's own test suite extends it. It requires PHPUnit only when a host extends it. A host supplies what is host-specific:

```php
abstract protected function createGate(?AuthenticatorInterface $authenticator = null,
                                       ?CapabilityCheckerInterface $capabilities = null): AccessGate;
abstract protected function actAsAnonymous(): void;
abstract protected function actAsUser(string|int $id, array $grantedKeys = []): void;
abstract protected function requirement(string $key): CapabilityRequirement;
abstract protected function request(string $method, bool $validToken): Request;
abstract protected function openSession(int|string $id): string;       // amendment of 2026-12-28
abstract protected function actWithSession(string $session): void;     // amendment of 2026-12-28
```

A host whose user ids are of one type only overrides `supportsIntegerIds(): bool` or `supportsStringIds(): bool` of the fixture (both `true` by default) to return `false`; the id type clause then drives `actAsUser()` with the declared type alone, and a host that declares neither fails it. A host whose authenticator cannot end the sessions of a person overrides `supportsEndingSessions(): bool` to return `false`, and the clauses on ending then require that `endAllSessions()` throws and leaves every session as it was (amendment of 2026-12-28).

The kit's final test methods cover: anonymous refused with `LoginRequired`; authenticated without a capability refused with `CapabilityDenied`; granted capability allowed; a capability the host does not know refused with `CapabilityDenied` (403), never 200 and never 500; a requirement with mixed scope sources refused (FW-018); login, then capability, then CSRF, in that order, with the resolver, the middleware and the action instrumented to show none of them ran before the decision; CSRF refused after login; a public opt-out reaches the action, and CSRF still applies to it unless the route opted out of CSRF; a missing authenticator, a missing checker and a missing verifier next to an authenticator fail closed; a guest user is not authenticated; the id keeps its type (`int`, UUID and numeric string, for the types the host declares); ending the sessions of a person refuses each one, keeps the current one only when asked and only for its own person, and leaves another person's open (amendment of 2026-12-28). The kit calls `AccessGate::decide()`, the same function as the listener. The standalone, Moodle and WordPress test suites each extend it. The kit belongs to the host-port conformance kits that FW-024 lists.

### Controller lifecycle

The controller receives no access flags. `setRequireLogin()`, `setRequireCapabilities()`, `setRequireCapabilityRequirements()`, `AuthorizationAwareInterface`, `CapabilityRequirementAwareInterface` and `PublicRouteAwareInterface` do not exist in the framework, and neither does the adapter hook `applyPlatformAuth()`: platform checks come through the two ports and the CSRF verifier.

`preHandle()` is not on the generic controller base. It belongs to Moodle's `MoodleControllerInterface`, and `handle()` is there too (FW-014). The generic base has `setRequest()`, which stores the request and calls the protected `initializeRequest()` hook (FW-022). The Moodle adapter's listener on `kernel.controller` at priority 40 calls `preHandle()`, so it runs after the gate (128) and the middleware refusal phase (64), and before argument resolution and the action.

**Moodle's course and enrolment check.** The enrolment check of `require_login($course, $cm)` is a host check that no generic port expresses. It runs in `MoodleControllerInterface::preHandle()`, before the arguments and the action, and never in `handle()`, which only sets up `$PAGE`. It decides nothing that the gate decides: login, capability and CSRF stay in the gate.

## Symfony/Laravel reference

Versions: `symfony/http-kernel` 7.4.25 and 8.1.13, `symfony/http-foundation` 7.4.25 and 8.1.13, `symfony/security-http` 7.4.24 and 8.1.12, `symfony/security-core` 7.4.25 and 8.1.13, `symfony/dependency-injection` 7.4.25 and 8.1.13, `symfony/console` 7.4.24 and 8.1.12, `laravel/framework` 13.45.0. Paths are inside each package.

| Our piece | Symfony / Laravel name | 7.4 | 8.1 | Behaviour that differs between 7.4 and 8.1 |
|---|---|---|---|---|
| Repeatable, class, method and function targets | `security-http` `Attribute/IsGranted` | `Attribute/IsGranted.php:24` | `Attribute/IsGranted.php:24` | none |
| Gate on `kernel.controller`, before arguments | `http-kernel` `HttpKernel::handleRaw()` dispatches `CONTROLLER`, then resolves arguments, then dispatches `CONTROLLER_ARGUMENTS` | `HttpKernel.php:183`, `:187`, `:190` | `HttpKernel.php:187`, `:191`, `:195` | same order |
| Exception thrown in a listener is rendered | `HttpKernel::handle()` catches `\Throwable` and calls `handleThrowable()` | `HttpKernel.php:78`, `:92` | `HttpKernel.php:81`, `:95` | none |
| Refusal by replacing the controller | `ControllerEvent::setController()` | `Event/ControllerEvent.php:54-79` | `Event/ControllerEvent.php:58-90` | 8.1 stores a flat list in the request attribute `_controller_attributes`, and `getAttributes('*')` returns it; 7.4 groups by class. Passing no attributes clears them in both |
| Attributes read only from class and method | `ControllerEvent::getAttributes()` | `Event/ControllerEvent.php:88-109` | `Event/ControllerEvent.php:99-123` | 7.4 returns a list per class name; 8.1 accepts `'*'` for a flat list. Neither reads ancestors or traits |
| Access check after arguments | `IsGrantedAttributeListener` | `EventListener/IsGrantedAttributeListener.php:40`, `:93` (`kernel.controller_arguments`, priority 20) | `EventListener/IsGrantedAttributeListener.php:55`, `:113`, `:117` | 7.4 always subscribes at priority 20. 8.1 subscribes at priority 20 only when `ControllerAttributesListener` is not loaded; when it is loaded (`EventListener/ControllerAttributesListener.php:115-119`, absent in 7.4), the check runs per attribute through `kernel.controller_arguments.<class>`, dispatched at priority -10000. Both are after argument resolution |
| Checker is a required constructor argument | `IsGrantedAttributeListener::__construct()` takes `AuthorizationCheckerInterface` | `EventListener/IsGrantedAttributeListener.php:35` | `EventListener/IsGrantedAttributeListener.php:36` | none |
| Capability port | `AuthorizationCheckerInterface::isGranted()` | `security-core` `Authorization/AuthorizationCheckerInterface.php:27` | `Authorization/AuthorizationCheckerInterface.php:27` | 8.1 declares the `AccessDecision` third parameter; 7.4 passes it as a commented signature |
| Laravel capability check, AND over abilities | `Illuminate\Auth\Access\Gate::check()`; `Illuminate\Auth\Middleware\Authorize::handle()` | `Auth/Access/Gate.php:350-355`; `Auth/Middleware/Authorize.php:55-59` | same (one Laravel version) | not applicable |
| Public marker | `AuthenticatedVoter::PUBLIC_ACCESS` and `AccessListener::supports()` | `security-core` `Authorization/Voter/AuthenticatedVoter.php:36`, `:50`; `security-http` `Firewall/AccessListener.php:45-55` | `AuthenticatedVoter.php:36`, `:45`; `AccessListener.php:45-55` | none in behaviour |
| 401 carries a challenge | `UnauthorizedHttpException::__construct()` | `http-kernel` `Exception/UnauthorizedHttpException.php:22-26` | same lines | none |
| Headers of an `HttpExceptionInterface` reach the response | `HttpKernel::handleThrowable()` | `HttpKernel.php:269-272` | `HttpKernel.php:274-277` | none |
| Laravel 401 and login redirect | `Illuminate\Auth\Middleware\Authenticate::unauthenticated()`; `Illuminate\Foundation\Exceptions\Handler::unauthenticated()` | `Auth/Middleware/Authenticate.php:99-108`; `Foundation/Exceptions/Handler.php:854-868` | same | Laravel sends no `WWW-Authenticate` |
| Target path in session | `TargetPathTrait`; `ExceptionListener::setTargetPath()` and `startAuthentication()` | `security-http` `Util/TargetPathTrait.php:26-44`; `Firewall/ExceptionListener.php:176-210` (the save is at `:208`) | same lines | none. Symfony saves for a safe method that is not XHR, with a session, and stores the full `getUri()` |
| Laravel intended URL | `Illuminate\Routing\Redirector::guest()`, `intended()`; session key `url.intended` | `Routing/Redirector.php:71-83`, `:95-97` | same | not applicable |
| Login redirect built from the request context | `HttpUtils::createRedirectResponse()`, `generateUri()` | `security-http` `HttpUtils.php:52-64`, `:171` | same | none. Symfony defaults to 302 |
| `redirectBack()` | `Illuminate\Routing\Redirector::back()`; `UrlGenerator::previous()` | `Routing/Redirector.php:45`; `Routing/UrlGenerator.php:163-176` | same | Laravel follows the `Referer` without a host check |
| Request helpers | `Request::isMethodSafe()`, `isXmlHttpRequest()`, `getPreferredFormat()`, `getBaseUrl()`, `getRequestUri()` | `http-foundation` `Request.php:1516`, `:1868`, `:1681`, `:945`, `:1064` | `Request.php:1509`, `:1861`, `:1674`, `:945`, `:1064` | none in behaviour |
| Port injected, never looked up | `ContainerInterface::NULL_ON_INVALID_REFERENCE` | `dependency-injection` `ContainerInterface.php:29` | `ContainerInterface.php:29` | none |
| Boot check before unused services are removed | `PassConfig::addPass()` default type `TYPE_BEFORE_OPTIMIZATION`; `RemoveUnusedDefinitionsPass` in the removing passes | `Compiler/PassConfig.php:26`, `:130`, `:87` | `Compiler/PassConfig.php:26`, `:131`, `:88` | none |
| Controllers found for the boot check | `RegisterControllerArgumentLocatorsPass`, tag `controller.service_arguments` | `http-kernel` `DependencyInjection/RegisterControllerArgumentLocatorsPass.php:54` | same line | none |
| User id is a string in Symfony | `UserInterface::getUserIdentifier(): string` | `security-core` `User/UserInterface.php:65` | `User/UserInterface.php:55` | none |
| Laravel guard id | `Illuminate\Contracts\Auth\Guard::id()` returns `int\|string\|null` | `Contracts/Auth/Guard.php:31-33` | same | not applicable |
| CSRF per route in Symfony, per middleware group in Laravel | `IsCsrfTokenValid` attribute (class, method and function targets); Laravel `Foundation/Configuration/Middleware.php::getMiddlewareGroups()` puts `StartSession` and `PreventRequestForgery` in the `web` group | `security-http` `Attribute/IsCsrfTokenValid.php:16-17` | `Attribute/IsCsrfTokenValid.php:17-18` | none; Laravel `Foundation/Configuration/Middleware.php:550-552` |
| Route listing command | `#[AsCommand]` | `console` `Attribute/AsCommand.php:19` (class only) | `Attribute/AsCommand.php:17` (class or method) | 8.1 also allows the attribute on a method; the framework puts it on the class |

## Deliberate exceptions

- **No `symfony/security-http` firewall, voters or `#[IsGranted]`.** Users and capabilities belong to the host, and the Symfony firewall does not run inside Moodle or WordPress. Two authorization models in one family would drift. The framework keeps its own attribute and two ports. FW-002 lists each `#[IsGranted]` argument that `#[Auth]` does not have, and why.
- **Moodle's course and enrolment check runs in `preHandle()`, not in the gate.** The check depends on `$course` and `$cm`, which the host resolves from the route, and no generic port can express it. It still runs before argument resolution and the action, at priority 40 on `kernel.controller`, so an enrolment refusal never reaches argument coercion or the action. Putting it in `handle()` would apply it after the action on the `render()` path. The test is in middag-io/moodle (see Consumer impact).
- **CSRF is part of the access gate and is active whenever an authenticator or a session is bound.** Symfony applies `#[IsCsrfTokenValid]` per route, and Laravel's middleware applies it to the web group, which starts a session on every request. The framework checks it for every route of a composition that has a session, with or without a login, because the request a forged form rides on is one that carries a session cookie, and a session can hold state (flash, a cart, a form draft) that a forged request changes. `AccessGate::csrfApplies()` holds that condition in one place.
- **The gate runs before argument resolution, on `kernel.controller`.** `#[IsGranted]` runs on `kernel.controller_arguments` at priority 20, so that an argument can be its `subject`. `#[Auth]` has no subject. Running first means an anonymous caller never triggers argument coercion or DTO validation, and gets 401, not 422.
- **An undeclared route requires login when an authenticator is bound.** Symfony and Laravel leave a route open unless an `access_control` rule or middleware covers it. The framework closes it by default, because the failure it prevents (a forgotten attribute that exposes an endpoint) cannot be seen in review of the route. `middag:routes:access --changed` lists what the default changes.
- **Declarations are read by the framework, not by `ControllerEvent::getAttributes()`.** Symfony reads the class and the method only. The framework reads ancestors, traits, prototypes and aliases, because PHP does not inherit attributes and a nearer `#[Auth]` must not erase an ancestor's requirement.
- **The opt-out `#[Auth(login: false)]` exists.** Symfony has no attribute opt-out (it uses `PUBLIC_ACCESS` in `access_control`). Without it, a default-deny model has no way to publish a route. It counts only in the concrete controller body.
- **Login redirect is 303, not 302.** The client must re-read the login page with GET whatever the method of the refused request. Inertia requests get 409 with `X-Inertia-Location`, as the Inertia protocol requires.
- **Target path is saved for Inertia visits.** Symfony skips XML HTTP requests. An Inertia visit is one, but its URL is the page URL, and the user expects to return to it.
- **Target path is a path and query, not a full URL.** Symfony stores `getUri()`. The framework stores `getRequestUri()` and `pull()` accepts only a local path, so a stored value can never send the user to another host.
- **`redirectBack()` checks the host.** Symfony's controller base has no such helper, and Laravel's follows any `Referer`. A same-host check removes the open redirect.
- **The default challenge is `Session`.** There is no standard scheme for cookie sessions. The header is required by RFC 9110, and the composition can replace it.
- **The id is `int|string`, not `string`.** Symfony's identifier is a string. Moodle and WordPress ids are integers, and an adapter returns them as such. `int|string` lets an adapter keep its integer, and a standalone application use a UUID, with no conversion layer.
- **`symfony/security-csrf` is a dependency of the framework although the gate does not use Symfony's security component.** The token manager is the one Symfony piece the session decision (FW-021) adopts. It does not give the framework a firewall. FW-021 writes down the weight this puts on Moodle and WordPress plugins and accepts it.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| One function decides, in the order login, capability, CSRF | tests/Http/Security/AccessGateTest (loginThenCapabilityThenCsrf) | coded |
| An anonymous caller never reaches a capability or CSRF refusal | tests/Http/Security/AccessGateTest (anAnonymousCallerGetsLoginRequiredBeforeAnyOtherCheck) | coded |
| Every pair of authenticator, declaration and caller gets the expected status | tests/Http/Security/AccessDefaultMatrixTest (everyRowOfTheMatrixAnswersItsStatus) | coded |
| With an authenticator, a route without `#[Auth]` requires login | tests/Http/EventListener/RouteAccessListenerTest (anUndeclaredRouteRequiresLoginWithAnAuthenticator) | coded |
| Without an authenticator, a route without `#[Auth]` is public | tests/Http/EventListener/RouteAccessListenerTest (anUndeclaredRouteIsPublicWithoutAnAuthenticator) | coded |
| `#[Auth(login: false)]` in the concrete body is public | tests/Http/AuthResolutionTest (theConcreteClassOptOutApplies) | coded |
| An opt-out on an ancestor is ignored | tests/Http/AuthResolutionTest (anAncestorClassOptOutDoesNotCarryOver) | coded |
| An opt-out in a trait is ignored | tests/Http/AuthResolutionTest (aTraitOptOutIsIgnored) | coded |
| An opt-out on an inherited method is ignored | tests/Http/AuthResolutionTest (anInheritedParentMethodOptOutIsIgnored) | coded |
| `#[Auth]` on an interface is refused with a `LogicException` | tests/Http/AuthResolutionTest (anAuthDeclaredOnAnInterfaceIsRefused) | coded |
| Declarations join across class, ancestors, traits and methods | tests/Http/AuthResolutionTest (threeLevelsInheritTheTopLoginAndCapabilities) | coded |
| `#[Auth]` is repeatable and every declaration must pass (AND) | tests/Http/Attribute/AuthTest (isRepeatableAndTargetsFunctions) | coded |
| Two `#[Auth]` on one target do not raise an `Error` | tests/Http/Security/AccessRequirementReaderTest (twoDeclarationsOnOneTargetAreJoined) | coded |
| A closure is read from its own attributes | tests/Http/Security/AccessRequirementReaderTest (aClosureIsReadFromItsOwnAttributes) | coded |
| The listener is on `kernel.controller` at priority 128 | tests/Http/EventListener/RouteAccessListenerTest (subscribesToKernelControllerAtPriority128) | coded |
| The gate applies to sub-requests | tests/Http/EventListener/RouteAccessListenerTest (theGateAppliesToSubRequests) | coded |
| Order is gate, route middleware, arguments | tests/Http/KernelListenerOrderTest (gateThenMiddlewareThenArguments) | coded |
| The resolver, the middleware and the action do not run before login, capability and CSRF are decided | tests/Conformance/AccessInvariantTest | coded |
| A refused request skips middleware and argument validation | tests/Http/KernelListenerOrderTest (anAnonymousCallerGets401NotAValidationError) | coded |
| The ports reach the listener by constructor only | tests/Http/EventListener/RouteAccessListenerTest (receivesPortsByConstructorAndNeverReadsTheContainer) | coded |
| A private authenticator survives the compile and guards the route | tests/Kernel/Container/PrivateAuthenticatorTest (aPrivateAuthenticatorStillGuardsTheRoute) | coded |
| Boot fails for `#[Auth]` without an authenticator, and the message names the route and the class | tests/Http/DependencyInjection/BootFailsOnUnverifiedAuthTest (theBootThrowsAndNamesTheRouteAndTheClass) | coded |
| Boot fails for `#[Auth]` without an authenticator | tests/Http/DependencyInjection/AccessConfigurationPassTest (failsWithoutAnAuthenticator) | coded |
| Boot fails for a capability without a checker | tests/Http/DependencyInjection/AccessConfigurationPassTest (failsWithoutACapabilityChecker) | coded |
| Boot fails for an authenticator without a CSRF verifier | tests/Http/DependencyInjection/AccessConfigurationPassTest (failsWithoutACsrfVerifier) | coded |
| A capability the host does not know gives 403, never 200 and never 500 | tests/Conformance/UnknownCapabilityDeniesTest | coded |
| A capability that nobody declares stops the start in `dev` and `test`, and in production refuses only its page, with a warning | tests/Http/DependencyInjection/UndeclaredCapabilityTest | coded |
| With no host, a capability that was taken away stops at the next request, a source that fails refuses, and a route with a capability and no source fails the boot | tests/Integration/StandaloneCapabilitySourceTest, tests/Http/Auth/SessionCapabilityCheckerTest | coded |
| Only the gate calls the authenticator, capability checker and CSRF verifier | tests/Architecture/AccessDecisionSingleSourceTest | coded |
| `#[Auth(login)]` without an authenticator fails closed at runtime | tests/Http/EventListener/RouteAccessListenerTest (aMissingAuthenticatorAnswers401AndNeverGrants) | coded |
| A missing checker denies at runtime | tests/Http/Security/AccessGateTest (aMissingCheckerDenies) | coded |
| A gate assembled by hand refuses a default that disagrees with the authenticator | tests/Http/Security/AccessGateTest (aDisagreeingPairIsRefusedAtConstruction) | coded |
| `#[Auth(login: false)]` with a capability or a requirement is refused | tests/Http/Attribute/AuthTest (anOptOutWithCapabilitiesOrRequirementsIsRefused) | coded |
| An opt-out next to a protecting declaration on the same target is refused | tests/Http/Security/AccessRequirementReaderTest (anOptOutNextToAProtectingDeclarationIsRefused) | coded |
| A static action reached as a first-class callable or `Closure::fromCallable()` reads as the array form, through the called class | tests/Http/Security/StaticCallableAccessTest (everyFormReadsAsTheArrayForm) | coded |
| `Public` with an authenticator, or `RequireLogin` without one, fails the boot | tests/Http/DependencyInjection/AccessConfigurationPassTest (anAccessDefaultThatDisagreesWithTheAuthenticatorFails) | coded |
| The standalone capability checker denies what it cannot evaluate | tests/Http/Auth/SessionCapabilityCheckerTest (deniesDefinitionClassNullScopeAndNonSystemScope) | coded |
| Login and logout rotate the session and the CSRF token | tests/Http/Auth/SessionAuthenticatorCsrfRotationTest (loginMigratesTheSessionAndClearsTheTokens, logoutInvalidatesTheSessionAndClearsTheTokens) | coded |
| CSRF is checked in the gate with the route's token id | tests/Http/Security/AccessGateTest (csrfUsesTheTokenIdOfTheRoute) | coded |
| CSRF still applies to a route that is public by `#[Auth(login: false)]` | tests/Http/Security/AccessGateTest (csrfStillAppliesToARouteThatIsPublicByOptOut) | coded |
| An authenticator with no verifier refuses an unsafe method and logs at `critical` | tests/Http/Security/AccessGateTest (aMissingVerifierWithAnAuthenticatorRejectsUnsafeMethods) | coded |
| `csrfApplies()` is true for an authenticator or a session and is the one condition | tests/Http/Security/AccessGateTest (csrfAppliesWithAnAuthenticatorOrASession) | coded |
| An app without an authenticator and with a session refuses a POST without a token with 403 `csrf_token_mismatch` | tests/Integration/CsrfWithoutAuthenticatorTest | coded |
| 401 carries `WWW-Authenticate` | tests/Http/EventListener/RouteAccessListenerTest (the401CarriesTheChallenge) | coded |
| Unauthenticated JSON request gets 401 | tests/Http/AuthGateTest (unauthenticatedJsonRequestGets401) | coded |
| Browser login redirect is 303 and uses the base path | tests/Http/EventListener/RouteAccessListenerTest (theLoginRedirectIs303UnderTheBasePath) | coded |
| Inertia request gets 409 with the login URL | tests/Http/AuthGateTest (unauthenticatedInertiaRequestGets409Location) | coded |
| The target path is saved in the session and pulled once | tests/Http/Security/TargetPathTest (savesForSafeRequestsAndPullsOnce) | coded |
| A target path that is not a local path is dropped | tests/Http/Security/TargetPathTest (aNonLocalPathGivesTheDefault) | coded |
| `redirectBack()` accepts the same host only | tests/Http/Controller/OpenRedirectRefererTest (aForeignRefererGoesToTheFallback) | coded |
| A same-host `Referer` whose path starts with `//` goes to the fallback | tests/Http/Controller/OpenRedirectRefererTest (aSameHostRefererWithADoubleSlashPathGoesToTheFallback) | coded |
| A relative `Referer` goes to the fallback | tests/Http/Controller/OpenRedirectRefererTest (aRelativeRefererGoesToTheFallback) | coded |
| The 303 after a failed validation applies the same rule | tests/Http/Controller/OpenRedirectRefererTest (theValidationRedirectUsesTheSameRule) | coded |
| One function decides whether a request expects JSON | tests/Http/Request/ExpectsJsonTest (xhrPreferredFormatAndRouteFormatDecideInOnePlace) | coded |
| Every session of a person ends in one call, the one that asks stays when asked, a refused session is invalidated whole, and the number is read once per request | tests/Http/Auth/SessionAuthenticatorEndSessionsTest, tests/Integration/StandaloneEndSessionsTest | coded |
| Two calls at the same time take two numbers, on SQLite, MySQL, MariaDB and PostgreSQL | tests/Http/Session/DatabaseSessionGenerationStoreTest, tests/Database/Matrix/SessionGenerationMatrixTest | coded |
| The user id is `int\|string` through the authenticator | tests/Http/Auth/SessionAuthenticatorTest (aUuidIdentityIsKeptAsAString) | coded |
| `UserContextStamp` carries `int\|string` and refuses an empty string | tests/Bus/Context/UserContextStampTest (carriesIntOrStringAndRefusesEmpty) | coded |
| `CommandSerializer` keeps the id type, with no cast | tests/Bus/CommandSerializerTest (testUserContextIdKeepsItsTypeForIntAndUuid) | coded |
| `CommandSerializer` rejects an id that is not `null`, int or non-empty string | tests/Bus/CommandSerializerTest (testUserContextIdOfAnotherTypeIsRejected) | coded |
| A command with an int id and one with a UUID cross a transport with the same type and value; `''`, an array and a float are rejected | tests/Bus/UserIdRoundTripTest | coded |
| The route report lists the routes whose access changes | tests/Http/Console/RoutesAccessCommandTest (changedListsRoutesWithDefaultSource) | coded |
| The report has a `csrf` column and `--strict` prints the exempt routes | tests/Http/Console/RoutesAccessCommandTest (theCsrfColumnIsCheckedExemptOrNone, strictPrintsTheExemptRoutesAndDoesNotFailForThem) | coded |
| The conformance kit passes on the standalone ports (`Http\Security\Conformance\AccessConformanceTestCase`, FW-024) | tests/Conformance/AccessDefaultsTest | coded |
| A bound `HostLoginPolicyInterface` is asked on every granted request; `loginRequired()` true answers as `LoginRequired`; `rememberTarget($request, $localTarget)` replaces `TargetPath::save()`, called only when it would save, with the validated local target; without it nothing changes | tests/Http/EventListener/HostLoginPolicyTest | coded |
| The kit is autoloadable, not in `autoload-dev` | tests/Architecture/ConformanceKitLayoutTest (FW-024) | coded |
| The controller interfaces carry no access flags or access role interfaces | tests/Http/Contract/ControllerInterfaceSegregationTest (controllerInterfaceHasNoAccessFlags) | coded |

## Consumer impact

**middag-io/moodle**

- Implements `AuthenticatorInterface` and `CapabilityCheckerInterface`, and the CSRF verifier of FW-021 (sesskey). `check()` is false for the Moodle guest user. `loginPath()` returns the full login URL. `id()` returns `?int`. The capability checker resolves the scope with `$requirement->scope($definition)` and denies on `null`.
- The Moodle kernel calls `AccessGate::decide()` through the listener. The controller base drops its `setRequireLogin()` and `setRequireCapabilities()` implementations and the login, capability and CSRF steps of `preHandle()`.
- Routes without `#[Auth]` become login-required. Run `middag:routes:access --changed` before upgrading and declare `#[Auth]` or `#[Auth(login: false)]` on each route.
- Moodle declares `preHandle()` and `handle()` on `MoodleControllerInterface` (FW-014) and its adapter listener calls `preHandle()` after the gate, at priority 40, registered after the framework's lifecycle listener. The enrolment check of `require_login($course, $cm)` runs in `preHandle()`, before the arguments and the action, and `handle()` only sets up `$PAGE`. The Moodle test `tests/Http/Controller/PreHandleEnrolmentTest (theEnrolmentCheckRunsBeforeArgumentsAndAction)` proves it. An entry that builds a form outside a kernel route calls `AccessRequirementReader` and `AccessGate::decide()` itself.
- The Moodle implementation of `UserContextResolverInterface::getCurrentUserId()` narrows the return to `?int`. Code that reads `UserContextStamp` accepts `int|string|null`.
- The Moodle test suite extends `AccessConformanceTestCase`.

**middag-io/wordpress**

- Implements the two ports and the nonce verifier. The REST permission callback calls `AccessRequirementReader` and `AccessGate::decide()`, so REST routes and page routes apply the same check, and REST requirements carry the same declaration scopes.
- Routes without `#[Auth]` become login-required. The same `--changed` report applies.
- The WordPress test suite extends `AccessConformanceTestCase`.

**Demo**

- The standalone composition binds `SessionAuthenticator`, `SessionCapabilityChecker` and the CSRF verifier of FW-021, with `AccessDefault::RequireLogin`. The shared `domain/` uses only `#[Auth]`, with no access code and no host class.
- The end-to-end suite runs the same permission-denied case on the standalone, Moodle and WordPress targets, with one expected outcome.

**Boilerplates**

- Every route declares `#[Auth]` or `#[Auth(login: false)]`. The boilerplate CI runs `middag:routes:access --changed --strict`, which fails on a route that depends on the default.
- A standalone application with UUID users logs in with `login(int|string)` and needs no id mapping.
