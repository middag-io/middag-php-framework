---
title: 'Standalone default composition: one final class, closed options, fixed listener order'
status: accepted
date: 2026-12-04
last-updated: 2026-12-29
lang: en
domains: [framework, runtime, security]
deciders: [leadership]
decision: 'StandaloneApp is a final @api class built by one create() call with closed, typed options; it assembles the container, kernel, console and listeners in a fixed order from one discovery point, and a guarantees pass fails the compile if a module removes a listener the composition promises.'
related: [FW-001, FW-007, FW-008, FW-010, FW-012, FW-015, FW-016, FW-019, FW-020, FW-021, FW-022, FW-023, FW-024]
enforced_by:
  mdgstan: []
  docs: []
  tests: [tests/Runtime/StandaloneCompositionTest, tests/Integration/StandaloneAppHttpTest, tests/Runtime/ModuleLoaderTest]
---

# FW-025: Standalone default composition: one final class, closed options, fixed listener order

## Context

An application that runs without Moodle or WordPress has to assemble many parts by hand: the container, the HTTP kernel, session, flash and CSRF, the error renderer, the logger, a console, a queue transport and a few security defaults. Done by hand, each application gets a different order and a different set of guarantees. The current state shows the cost:

- the demo assembles about 260 lines of wiring itself;
- the session and CSRF layers sit in a PSR-15 stack in front of the kernel, so the order is a convention of one entry script;
- services, routes and module hooks are each found by their own directory scan (three discovery points);
- CORS is answered twice, once by a middleware and once by the kernel for `#[Cors]`;
- the logger writes to the PHP error log with no redaction;
- a module has no way to add a container extension or a compiler pass in a standalone application.

The framework also promises security defaults for the standalone runtime: login required by default when an authenticator exists, CSRF on unsafe methods for every request that has a session, with or without a login, hardened cookies, no detail in a 500, trusted proxies and hosts set by the application, and an SSRF-safe HTTP client. A promise like that is only real if the library ships the composition that carries it, and if that composition cannot be opened by accident with a loose options array.

This ADR fixes one class, `Middag\Framework\Runtime\StandaloneApp`, its closed options, the fixed order of everything it wires, and how modules join it. Services, facades and module hooks follow FW-022. Access, session and CSRF listeners follow FW-020 and FW-021. The HTTP kernel follows FW-001. Messenger and the scheduler follow FW-008. The HTTP client, mailer and cache follow FW-023.

## Decision

### The class

`Middag\Framework\Runtime\StandaloneApp` is `final`, marked `@api`, with a private constructor and one static factory. Options are typed named parameters. There is no options array, no builder and no setter, so an unknown option cannot exist.

```php
/** @api */
final class StandaloneApp
{
    public static function create(
        string $projectDir,
        AuthenticatorInterface|string|NoAuthenticator $authenticator, // string: class-string<AuthenticatorInterface>
        bool $debug = false,
        AccessDefault $accessDefault = AccessDefault::RequireLogin,
        ?string $environment = null,
        SessionCookieOptions $cookie = new SessionCookieOptions(),
        FlashBagInterface $flashBag = new FlashBag(),
        array $trustedProxies = [],                  // list<string>
        int $trustedHeaders = StandaloneApp::DEFAULT_TRUSTED_HEADERS,
        array $trustedHosts = [],                    // list<string> (regex, without delimiters)
        ?ExceptionRendererInterface $renderer = null,
        ?LoggerInterface $logger = null,
        array $modules = [],                         // list<class-string<AbstractModule>>
        array $transports = [],                      // array<string, string> name => DSN
        ?string $failureTransport = null,
        ?string $databaseUrl = null,                 // DBAL URL
        string $mailerDsn = 'null://null',
        ?Cors $cors = null,                          // global CORS response headers, never a preflight
        ?RateLimitPolicy $rateLimit = new RateLimitPolicy(),
        SecurityHeaders $securityHeaders = new SecurityHeaders(),
        ?InertiaConfiguration $inertia = null,      // Inertia pages; null renders none (FW-016)
        ?string $storageDirectory = null,            // root of the default filesystem; null is <projectDir>/var/storage
        array $delivery = [],                        // array<class-string, Delivery> (FW-008)
        string $scheduleTimezone = 'UTC',            // the zone of a schedule that names none (FW-008)
        ?ScheduleOptions $schedule = null,           // the turn and the state of the schedules (FW-008)
        int $sessionLifetime = 43200,                // seconds from the login to the end of a session (amendment of 2026-12-28)
        ?string $version = null,                     // the version of the application, in each line of the log (amendment of 2026-12-28)
        ?BootFailurePolicyInterface $failurePolicy = null, // a module that fails; null stops the start (amendment of 2026-12-28)
        ?MaintenanceGateInterface $maintenance = null, // null is never in maintenance
        ?string $maintenanceCapability = null,       // who goes in during the maintenance
        ?string $mailSafeAddress = null,             // out of production, the one address that receives every e-mail (amendment of 2026-12-29)
    ): self;

    public function handle(Request $request): Response;       // kernel handle, catch on
    public function terminate(Request $request, Response $response): void; // kernel terminate, resets request-scoped services
    public function run(Request $request): void;              // handle, send(), terminate(); the entry script builds the request
    public function console(): Symfony\Component\Console\Application;
    public function container(): Psr\Container\ContainerInterface; // public ids only
}
```

The `inertia` option is the one source of the Inertia configuration (FW-016, FW-006): an immutable `Middag\Framework\Http\Inertia\InertiaConfiguration` (bundle path or version, URL generator, HTML bootstrap, mount id), registered as a service and read by `InertiaRequestListener`. The composition registers no shared props provider of its own: the application's services that implement `SharedPropsProviderInterface` are autoconfigured by service discovery and are the only source of shared props besides the framework's flash, errors and CSRF listeners. With null, the listener is not registered and an `InertiaResponse` throws a `LogicException`. The composition calls no static Inertia seam at boot.

`terminate()` dispatches `kernel.terminate`, which runs `HttpResetServicesListener` (FW-016), so request-scoped state such as the Inertia shared props does not pass to the next request. `run()` calls it after `send()`. A caller of `handle()`, such as a test or a long-running runtime, calls `terminate()` once per request.

`StandaloneApp` is the only standalone composition. The framework has no `Runtime\StandaloneRuntime`: the database connection, the bus and the worker are services of this composition, and the worker is `messenger:consume` (FW-008).

Option table:

| Option | Type | Rule |
|---|---|---|
| `projectDir` | `string` | Absolute, existing directory. Holds `src/`, optional `config/services.php` and `var/`. |
| `debug` | `bool`, default `false` | Whether an error shows its details. Hidden by default (amendment of 2026-12-29; before, it had no default). True is refused when the environment is production; a staging environment, which is not the production (FW-022), may use it. Amendment of 2026-12-28. |
| `authenticator` | `AuthenticatorInterface\|class-string<AuthenticatorInterface>\|NoAuthenticator` | Required. An instance, or the class of a concrete authenticator (`SessionAuthenticator::class`), which the composition registers as a private, autowired service. `NoAuthenticator::None` is the only way to run without one, and it is a case of a single-case enum. Any other string fails `create()`. |
| `accessDefault` | `AccessDefault` (enum: `RequireLogin`, `Public`), default `RequireLogin` | Closed by default (amendment of 2026-12-29; before, it had no default). It is the explicit access default of FW-020 for a route without `#[Auth]`. With an authenticator it must be `RequireLogin`; with `NoAuthenticator::None` it must be `Public`, written out. |
| `environment` | `?string` | The raw value is passed to `DiscoveryConditions::normalize()` (FW-022), so its aliases are accepted and an unknown value fails `create()`. Null or an empty value reads it from `MIDDAG_ENV` or `APP_ENV`; when nobody says it, `create()` fails, because no value is safe for everybody (amendment of 2026-12-28; before, null meant `dev` when `debug` was true and `prod` otherwise). A variable with an unknown name fails `create()` too; before, it counted as `prod`. The resolved value sets `kernel.environment`, the cache directory, the session storage, the route `env` and the transport checks. The name as it was said is also reported to `Environment::reportHostHint()`. The composition's environment decides: when the `PHPUNIT_TEST` constant or a `MIDDAG_ENV` / `APP_ENV` value (from the process environment, `$_SERVER` or `$_ENV`, where a dotenv loader writes it) names another environment (`ci` and `testing` count as `test`), `create()` throws an `InvalidArgumentException` before anything is composed. The hint is reported only once every option passed, so a refused composition leaves none behind. `#[When]` in discovery, the dump class name, `kernel.environment` and the test-services locator therefore always see one environment. A variable that agrees, or none, is accepted. |
| `cookie` | `SessionCookieOptions` | Final readonly value object, see "Cookies". |
| `flashBag` | `Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface` | Default `FlashBag` (a message lives until it is read). `new AutoExpireFlashBag()` is the Symfony choice for exactly one request (FW-021). |
| `trustedProxies` | `list<string>` | IPs, CIDR ranges or `PRIVATE_SUBNETS`. See "Trusted proxies and hosts". |
| `trustedHeaders` | `int` | A `Request::HEADER_*` bit set. Default `HEADER_X_FORWARDED_FOR \| HEADER_X_FORWARDED_PORT \| HEADER_X_FORWARDED_PROTO`, as Symfony's kernel. |
| `trustedHosts` | `list<string>` | Host regexes for `Request::setTrustedHosts()`. Required non-empty when `debug` is false. |
| `renderer` | `?ExceptionRendererInterface` | Null means the framework default (the debug renderer when `debug`). |
| `logger` | `?LoggerInterface` | Null means a Monolog logger on the PHP error log. Either way the logger is wrapped, see "Logging and rendering". |
| `modules` | `list<class-string<AbstractModule>>` | Closed list. See "Modules". |
| `transports` | `array<string, string>` | Transport name to Messenger DSN. Empty means every message is handled in the request (`sync://`). |
| `delivery` | `array<class-string, Delivery>` | What happens with a lost delivery and the total time, by message class (FW-008, Delivery of each type). Default `[]`. |
| `failureTransport` | `?string` | Must name a key of `transports`. Required when a durable transport is configured. |
| `scheduleTimezone` | `string` | The time zone of a schedule that names none (FW-008, Scheduler). Default `UTC`, whatever the server has. |
| `schedule` | `?ScheduleOptions` | A `LockFactory` of `symfony/lock` and a cache: the turn and the state of the schedules (FW-008, Scheduler, amendment of 2026-12-28). Default null: a schedule does not start, and the error names this option. `symfony/lock` stays a suggested package. |
| `databaseUrl` | `?string` | DBAL URL of the one connection. Required by a `doctrine://` DSN. Needs `doctrine/dbal` (a suggest); without the option the composition loads no Doctrine DBAL class, so the package may be absent. |
| `mailerDsn` | `string` | Default `null://null`. |
| `mailSafeAddress` | `?string` | Out of production, the one address that receives every e-mail (FW-023, Mail). Default null: out of production nothing is sent, with a warning in the log for each message. In production it has no effect. `staging` is not production. What is not an address fails `create()`. Amendment of 2026-12-29. |
| `cors` | `?Cors` | Global CORS policy, the same `Middag\Framework\Http\Attribute\Cors` type a route carries. It adds response headers only, never answers a preflight, and leaves alone the answer that a route gives to one (see "CORS"). Null means no global policy. |
| `rateLimit` | `?RateLimitPolicy` | Default is on. Null turns it off, on purpose and visibly. |
| `securityHeaders` | `SecurityHeaders` | Final readonly value object, see "Security headers". |
| `inertia` | `?InertiaConfiguration` | See above. Null renders no Inertia page. |
| `storageDirectory` | `?string` | Absolute path, the root of the default `FilesystemInterface` (`LocalFilesystem`). It need not exist; the filesystem creates it on the first write. A relative or empty path fails `create()` naming the option. Null means `<projectDir>/var/storage`, beside the cache under `var/` as in Symfony. A project that binds its own `FilesystemInterface` ignores it. The default accepts none of the two risks of a write (amendment of 2026-12-28); a project on a disk that needs one binds `LocalFilesystem` with the declaration in `config/services.php`. |
| `sessionLifetime` | `int` | Seconds from the login to the end of a session of `SessionAuthenticator`, even in use (FW-020). Default 43200, 12 hours. Below 1 fails `create()`. See "The end of a session". Amendment of 2026-12-28. |
| `version` | `?string` | The version of the application, which each line of the log says. Null writes `unknown`. Amendment of 2026-12-28. |
| `failurePolicy` | `?BootFailurePolicyInterface` | What happens when a module fails in `register()` or `boot()` (FW-012). Null stops the start. `BootIsolateFailurePolicy` isolates the modules the application lists as of a third party. Amendment of 2026-12-28. |

`StandaloneApp::create()` fails early, with a message that names the option, in these cases:

- `accessDefault` is `RequireLogin` and `authenticator` is `NoAuthenticator::None`;
- `accessDefault` is `Public` and `authenticator` is an authenticator;
- nobody says the environment, or a wrong name is given in the option or in a variable (amendment of 2026-12-28);
- `debug` is true and the environment is the production (amendment of 2026-12-28);
- `debug` is false and `trustedHosts` is empty;
- `trustedProxies` holds `*`, `**`, `REMOTE_ADDR`, an entry with surrounding blanks, or a range that covers a whole address family in any spelling (`0.0.0.0/0`, `0.0.0.0/00`, `::/0`, `::0/0`, `1.2.3.4/0`): the check matches two addresses of opposite halves of the family, not a string;
- `modules` is invalid (see "Modules");
- a `transports` DSN has no registered factory, or names `in-memory://` while the environment is `prod`;
- a `doctrine://` DSN is used with no `databaseUrl`, or without `symfony/doctrine-messenger` and `doctrine/dbal` installed (the message names the package);
- a durable transport exists and `failureTransport` is null or not a key of `transports`;
- the environment is `prod` and the failure transport of a transport that is not `sync://`, its own or the one of `failureTransport`, is `sync://`;
- trusted proxies or hosts were already set in this process to different values, compared through `Request::getTrustedProxies()`, `getTrustedHeaderSet()` and `getTrustedHosts()`, where an empty current value counts as unset (see "Trusted proxies and hosts").

Amendment of 2026-12-28. All the wrong options are told at once: one error is thrown as it is, and two or more in one `InvalidArgumentException` whose message lists them. The process-wide values are compared only after every option passed. An empty value counts as one not given: `databaseUrl`, `failureTransport` and the environment, and the empty entries of `trustedHosts` and `trustedProxies`, are read as absent. An empty DSN of `transports` and an empty `mailerDsn` are refused.

A reflection test fixes the parameter list of `create()` to the table above. Adding an option is a change of this ADR.

### Boot sequence

`create()` runs one fixed sequence. No step is replaceable.

1. Validate the options. Apply trusted proxies and hosts.
2. Create the `ContainerBuilder`. Register the default bindings as separate named calls: `FrameworkDefaults::register()` (FW-022), `HttpKernelFactory::register()` (FW-001) and `MessengerDefinitions::register()` (FW-008), then `MessengerConfigurator::configure()` with the `transports` and `failureTransport` options. Then the composition's own definitions. Composition ids carry the prefix `middag.standalone.`.
3. Register the objects given as options (`authenticator` when it is an instance, `renderer`, `logger`, `flashBag`) as synthetic services. An `authenticator` given as a class is registered as a private, autowired service under its class, aliased as `AuthenticatorInterface`, so its session and CSRF token storage are the composition's own. The value objects (`cookie`, `securityHeaders`, `rateLimit`, `cors`) enter the container as parameters flattened to arrays of scalars, because `PhpDumper` refuses an object parameter. `databaseUrl`, `mailerDsn` and the DSNs of `transports` are never parameters: they reach the definitions through the synthetic service `middag.standalone.options`, which holds them and is set in step 8, so the dumped file holds no DSN. A transport is built by that service's factory method from the DSN of the boot, reading `%%` as `%` as the container does; the rewritten definition keeps the serializer as its third argument, where `MessageRoutingPass` reads it (FW-008). A DSN is read with the container's grammar: `%%` is a literal percent sign, and `%name%` or `%env(NAME)%` is a reference. A DSN with a reference stays a definition argument that the container resolves, and it is the reference alone (`%env(MESSENGER_DSN)%`, `%queue_dsn%`) or a literal scheme followed by one reference (`redis://%env(REDIS)%`). Any other literal text beside a reference, such as a user and password before `%env(HOST)%`, fails the boot with a `LogicException` that names the transport and only the scheme, because the dump would hold that text. The dump then holds the reference to an environment variable and never its value. The value of a container parameter is part of the container, so it is written into the dump, as in Symfony's FrameworkBundle: a secret belongs in an environment variable, not in a parameter. The guarantee covers the DSN: the values of `TransportOptions::$options` are definition arguments and are written into the dump, so a credential goes in the DSN or in an environment variable, never in the options. The refusal names the scheme only when `://` follows it, and the DSN is read from left to right as the parameter bag reads it (`%%` or `%name%`), so a lone `%` the container would take for the start of a reference is refused the same way, never reported with a piece of the DSN. Set the `kernel.debug` parameter from `debug` and the `kernel.environment` parameter from the resolved environment: `HttpKernelFactory` and the argument resolver pass read `kernel.debug` (FW-001, FW-019, FW-012). The compiled container stays dumpable, and `set()` accepts synthetic ids on the dumped container (FW-022).
4. Run `ServiceDiscovery` once (see "One discovery point"), then load the project's `config/services.php` if it exists, so explicit definitions win.
5. Apply the modules: `ModuleLoader::applyTo($container)` registers each extension, loads it with no config, and calls `build()` (FW-022, Component composition).
6. Call `KernelPasses::register($container, $facadeClasses)`, with `$facadeClasses` the list `ServiceDiscovery` recorded (FW-022), last before the compile, as FW-012 orders. `KernelPasses::register()` calls the idempotent `EventDispatcherRegistrar::register()` (FW-007), so the composition makes one call for both. The facade class list exists only after step 4. `KernelPasses` runs after the modules, so a module's tags and definitions are in the builder when the framework's passes read them.
7. Compile once, and dump with `PhpDumper` into `<projectDir>/var/cache/<environment>`. The cache class name includes the environment and the debug flag, as FW-022 keys it, and adds a hash of every option except the objects `authenticator`, `renderer`, `logger` and `flashBag` (the class of the authenticator, and whether it was given as a class, are in the hash): the module list, the value objects and the DSNs are all covered, so a changed option never loads a stale dump. Only the hash enters the key, never a DSN.
8. Set the synthetic services, `middag.standalone.options` included. Set the facade container in the default slot. Call `register()` then `boot()` of each module in dependency order, both under the `failurePolicy` option: with none, a module that fails stops the application (amendment of 2026-12-28; before, the policy was fixed and `register()` ran outside it).
9. Get `http_kernel` from the compiled container (public through `middag.host_entry`, FW-001) and build the console application.

`StandaloneApp::handle()`, `run()`, `console()` and `container()` read these ids by id: `http_kernel`, `console.command_loader` and the worker factory. Each carries the tag `middag.host_entry` or is injected into a class that does, so `HostVisibilityPass` is the only caller of `setPublic(true)` (FW-022). `container()` exposes only host entries and facade accessors.

The container is compiled once and never changed afterwards (FW-012).

### Listeners and their order

The composition registers its listeners through the official tags (`kernel.event_listener`, `kernel.event_subscriber`), so a module sees the same dispatcher. Priorities follow Symfony's convention: higher runs first.

| Event | Priority | Listener | Defined in |
|---|---|---|---|
| `kernel.request` | 384 | `Http\Inertia\InertiaRequestListener::onSettings` (only with the `inertia` option): resets and writes the Inertia configuration; no provider runs (amendment of 2026-12-28) | FW-016, FW-001 |
| `kernel.request` | 1024 | `Http\EventListener\RequestIdListener::begin` (the id of the request, main request only) | FW-001 |
| `kernel.request` | 384 | `Http\Inertia\InertiaRequestListener` (only with the `inertia` option): resets and writes the Inertia configuration and the props of the shared props providers | FW-016, FW-001 |
| `kernel.request` | 256 | Symfony `ValidateRequestListener` (trusted hosts, trusted proxies) | Symfony |
| `kernel.request` | 252 | `Http\EventListener\RateLimitListener` | this ADR |
| `kernel.request` | 251 | `Http\Inertia\InertiaRequestListener::onSharedProps` (only with the `inertia` option): the props of the shared props providers | this ADR (amendment of 2026-12-28) |
| `kernel.request` | 250 | `Http\EventListener\CorsListener::onRequest` (preflight, only for a route with `#[Cors]`) | this ADR |
| `kernel.request` | 128 | `RequestSessionListener` (`setSession()`) | FW-021, the priority of Symfony's `AbstractSessionListener` |
| `kernel.request` | 120 | `Http\Session\FlashShareListener` (reads the flash bag when `hasPreviousSession()`) | FW-021 |
| `kernel.request` | 32 | router | Symfony `RouterListener` |
| `kernel.controller` | 128 | `RouteAccessListener`: login, then capability, then CSRF (inside the access gate) | FW-020, FW-021 |
| `kernel.controller` | 118 | `CsrfTokenShareListener` (the gate priority minus 10): shares the token after the gate accepted | FW-021 |
| `kernel.controller` | 64 | route middleware, refusal phase | FW-001, FW-020 |
| `kernel.view` | 8 | `Http\Inertia\InertiaRequestListener::onView` (only with the `inertia` option): builds the page for the recorded request | FW-016, FW-001 |
| `kernel.response` | 1024, -256 | `Http\EventListener\RequestIdListener` (`X-Request-Id` in the answer) | FW-001 |
| `kernel.response` | -15 | `Http\EventListener\CorsListener::onResponse` (CORS headers of the route policy or the `cors` option, every response, errors and 429 included) | this ADR |
| `kernel.response` | -100 | `XsrfCookieListener` (authenticator only) | FW-021 |
| `kernel.response` | -200 | `Http\EventListener\SecurityHeadersListener` | this ADR |
| `kernel.response` | -1000 | `SessionCacheControlListener` | FW-021, the priority of `AbstractSessionListener` |
| `kernel.response` | -1001 | `SaveSessionListener` (standalone only) | FW-021 |
| `kernel.terminate` | -1024 | `Kernel\EventListener\HttpResetServicesListener` | FW-016, FW-001 |
| `kernel.terminate` | -2048 | `Http\EventListener\RequestIdListener::end` | FW-001 |

The order session, then flash, then CSRF holds by construction:

- the session starts at 128, so the flash listener and the CSRF token storage always have a session;
- the flash listener runs before any refusal, so a refused request still carries the messages of the preceding request into the error page;
- CSRF is verified inside the access gate of `RouteAccessListener` (128), after login and capability and before route middleware, value resolvers and the action. An anonymous request gets the login answer, not a CSRF answer. The token is shared by `CsrfTokenShareListener` at 118, after the gate accepted the request.
- CSRF is part of the access gate and is active whenever there is a session, with or without a login or an authenticator. The composition always owns a session, so it binds the CSRF verifier and registers `CsrfTokenShareListener` and `XsrfCookieListener` for `NoAuthenticator::None` as for an authenticator (FW-020, FW-021). An unsafe method (POST, PUT, PATCH, DELETE) on a request that has a session must carry a valid token, or the request gets 403 with the code `csrf_token_mismatch`. A visitor with no session who posts to a public route must prove the origin of the request instead (since 2026-12-28, FW-021). The guarantees pass requires all three.
- The condition lives in one place, `AccessGate::csrfApplies()` (FW-020), which `StandaloneApp::csrfEnabled()` only forwards to with the authenticator flag and the session flag (always true here). The binding of the verifier, the registration of the two CSRF listeners and the guarantee entries of the guarantees pass all read it (the pass through the parameter `middag.standalone.csrf_enabled`), so the rule is written once.
- On `kernel.controller` the order gate, route middleware, then argument resolution is kept by `ReservedListenerPriorityPass` (FW-001): a listener outside the `Middag\Framework\` namespace cannot use priority 64 or above there, so it cannot run before the gate or between the gate and the middleware.

Security headers run at -200: after Symfony's `ErrorListener::removeCspHeader` (-128), which removes `Content-Security-Policy` from the debug error page, and after the `XSRF-TOKEN` cookie at -100. They run before the session Cache-Control and save listeners. The header listener never overwrites a header the response already carries.

**Guarantees pass.** `Middag\Framework\Runtime\Container\GuaranteesPass` (`@internal`) is registered twice, both times at priority `PHP_INT_MIN`, so it runs last of its type. The first, in `PassConfig::TYPE_BEFORE_REMOVING`, runs after `RegisterListenersPass` (FW-007, same type, priority 0) has turned the tags into `addListener` calls on `event_dispatcher`, and inspects those calls, which carry the final event and priority, before unused services are removed; it checks the listeners and the two chains below. The second, in `PassConfig::TYPE_AFTER_REMOVING`, checks the listeners again, so a pass that runs later in the removing phase cannot drop one. It checks that every listener of the table above is still registered with its event, its priority and its class (the definition's class is the guaranteed class or a subclass of it; `RateLimitListener` only when the `rateLimit` option is not null; the CSRF verifier, `CsrfTokenShareListener` and `XsrfCookieListener` only when the parameter `middag.standalone.csrf_enabled` is true, and the compile fails when that boolean parameter is missing; `InertiaRequestListener` only when the `inertia` option is set). The trusted-network setup itself is process state applied by `create()` before the compile; the pass guards the listener that enforces it, `ValidateRequestListener`. It also follows the chain of `Symfony\Contracts\HttpClient\HttpClientInterface` through aliases, decorators, arguments and factories until it reaches the guarded client of FW-023 (`GuardedHttpClient`, or `HttpClientFactory::create()` without the private-network opt-out), and the chain of `Psr\Log\LoggerInterface` until it reaches `RedactingLogger`. If a module or `config/services.php` removed, re-prioritised or replaced a listener, or broke either chain, the compile fails and names the service. A module can add listeners, decorate services and replace the renderer or logger, but it cannot silently drop a guarantee.

### Access

- `authenticator` is injected, so using it keeps it alive in a container where services are private (FW-022).
- With an authenticator, `accessDefault` must be `AccessDefault::RequireLogin`, so a route without `#[Auth]` requires login. The pair `Public` with an authenticator fails `create()`, so an authenticated composition never opens a route by omission. A route opts out only with `#[Auth(login: false)]` (FW-020).
- With `NoAuthenticator::None`, `accessDefault` must be `Public`. A route that carries `#[Auth]` or a capability requirement makes the compile fail with the route and the class named (FW-020). Nothing is opened silently.
- With an authenticator the composition binds the capability checker of FW-020 unless the project binds its own. That checker reads the `CapabilitySourceInterface` the application binds; a route that requires a capability with neither one makes the compile fail, naming the route and what to bind (amendment of 2026-12-28). The composition also binds, unless the project binds its own `UserContextResolverInterface`, a resolver over the authenticator (`StandaloneUserContextResolver`, `@internal`) that answers the authenticator's user during a request and `null` with no request, without building the authenticator, so the bus stamps who is acting (FW-008, "Who stamps the user context") and a CLI command or a worker never builds the session; without one the null resolver of `FrameworkDefaults` stays and the bus stack is FrameworkBundle's. In every case it binds `SymfonyCsrfTokenVerifier` of FW-021, as decided by `StandaloneApp::csrfEnabled()` (the CSRF port has no default, so a composition without one fails the compile). The option takes an instance or a class-string. An authenticator that needs services of the container, such as the framework's `SessionAuthenticator` (the composition's session and `ClearableTokenStorageInterface`), is given as its class: `authenticator: SessionAuthenticator::class`. The composition registers it as one private, autowired service under its class and aliases `AuthenticatorInterface` to it, so a controller receives it by either type and no forwarding object stands in for the session. A class-string that names no concrete class implementing `AuthenticatorInterface` fails `create()` naming the option. The type stays closed: an instance, a class-string, or `NoAuthenticator::None`; no array of arguments.

### Cookies

`SessionCookieOptions` is a final readonly value object:

```php
final readonly class SessionCookieOptions
{
    public function __construct(
        public ?string $name = null,   // null: '<application id>_session'
        public int $lifetime = 0,
        public string $path = '/',
        public ?string $domain = null,
        public ?bool $secure = null,   // null: Secure when the request is secure
        public string $sameSite = Cookie::SAMESITE_LAX,
        public string $xsrfCookieName = 'XSRF-TOKEN',
    ) {}
}
```

- There is no `httpOnly` field. The session cookie is always `HttpOnly`.
- `secure: null` means the flag follows `Request::isSecure()`, which honours the trusted proxies.
- `sameSite` is `lax`, `strict` or `none`. `none` requires `secure: true`.
- The `XSRF-TOKEN` cookie of FW-021 takes `path`, `domain`, `secure` and `sameSite` from the same object. It is the only cookie that is not `HttpOnly`, because the front end reads it.
- `xsrfCookieName` names that cookie, `XSRF-TOKEN` by default, the name the axios client reads. Change it only when two applications share an origin and a cookie path, where one cookie would overwrite the other, and give the client the same name (axios `xsrfCookieName`). It holds only letters, digits, `_` and `-`, and it cannot be the session cookie's name. A browser keeps a cookie whose name starts with `__Secure-` only with `Secure`, and one that starts with `__Host-` only with `Secure`, `Path=/` and no `Domain`. The composition does not check these prefixes: with such a name, set `secure: true`, keep `path` at `/` and leave `domain` null (for `__Host-`), or the browser drops the cookie and every unsafe request of the client is refused with `csrf_token_mismatch`. The session cookie name follows the same browser rule.
- The composition layers these values over the current ini and passes them to the `SessionOptionsResolver` of FW-021, which never loosens a hardened ini value. `name` becomes the storage's session name. `secure: true` becomes the resolver's `$secure` argument. `secure: false` only means do not force the flag, and is refused unless `debug` is true.
- The storage comes from `SessionStorageFactory` of FW-021: native on a web SAPI (the built-in server included), and `MockArraySessionStorage` only when the resolved environment is `test`. A request handled through `handle()` on the CLI SAPI in any other environment throws a `LogicException`, because one shared mock session would carry a user's data to the next request.

### The end of a session

Amendment of 2026-12-28. `SessionCookieOptions::$lifetime` says how long the browser keeps the cookie; the server decides when the session ends, with `sessionLifetime`.

- The composition gives the option as `$lifetime` to every `SessionAuthenticator` definition that does not set one: the class given as `authenticator`, and one that the project defines for its own authenticator to wrap.
- The record of a session that nobody closed is erased by the sweep of PHP. The composition raises `session.gc_maxlifetime` to one day, or to `sessionLifetime` when it is longer, so a record is never erased before its session ends and is erased at most that long after its last use. A larger value of the ini stays, because the applications of one `session.save_path` share one sweep. The composition does not turn the sweep on where `session.gc_probability` is 0: there the system does it, and PHP may not have the permission to list the directory.

### Trusted proxies and hosts

- `trustedProxies` takes explicit IPs, CIDR ranges or `PRIVATE_SUBNETS`. It never takes a wildcard or `REMOTE_ADDR`, because those trust whoever connects. With an empty list, no proxy is trusted and `X-Forwarded-*` headers are ignored.
- `trustedHeaders` is the bit set passed to `Request::setTrustedProxies()`.
- `trustedHosts` is passed to `Request::setTrustedHosts()`. Symfony's `ValidateRequestListener` (256) then rejects an untrusted `Host` with a 400. With `debug` true, an empty list is accepted, so local servers work without setup.
- Both calls set process-wide static state in HttpFoundation. The composition calls them once, in step 1, as Symfony's kernel does at boot. A second `StandaloneApp` in the same process with different values throws a `LogicException`. The comparison reads `Request::getTrustedProxies()`, `getTrustedHeaderSet()` and `getTrustedHosts()`, and an empty current value counts as unset, because the getters cannot tell an empty value from one never set. The composition keeps no flag of its own. With the same values the second app is accepted. Tests reset the state with `Request::setTrustedProxies([], -1)` and `Request::setTrustedHosts([])`.
- Rate limiting, secure-cookie detection and `redirectBack()` all read `Request::getClientIp()` and `isSecure()`, so they follow these two options and nothing else.

### One discovery point

`ServiceDiscovery` (FW-022) is the only code that scans a directory. The composition calls it once over a list of resources: `<projectDir>/src`, then the directory of each enabled module class. A module directory inside an already registered resource is skipped, so no class is registered twice. A class belongs to the listed module with the deepest namespace that contains it; the definitions, and the aliases to them, that belong to a module that is not enabled are removed after the discovery, so a disabled module brings no route, command, service or hook, wherever its directory is.

- **Services.** `registerClasses()` with the default `exclude` of FW-022.
- **Controllers and routes.** The discovery registers `Symfony\Component\Routing\Attribute\Route` and `#[AsController]` for autoconfiguration, as Symfony's `FrameworkExtension` does. A class with `#[Route]` gets the tags `controller.service_arguments` and `routing.controller`. Routes are loaded from the classes of services tagged `routing.controller` with Symfony's `AttributeServicesLoader`, fed by `RoutingControllerPass`. The composition has no route directory scan: `RouteLoader::discoverRoutes()` has no caller in it, and the route loader never calls `setPublic(true)`.
- **Hooks.** Module hooks come from services tagged `middag.hook_register` (FW-022). `AbstractModule` does not scan for `*Controller` or `*Hooks` file names, and it does not match hooks by namespace. The binding is explicit: a module lists its hook register classes in `protected const HOOKS`, and `AbstractModule::registerHooks()` reads each from the hook locator and calls `register(HookManagerInterface $hooks)` with the container's hook manager, once per boot. A register is an autowired service, so it takes its dependencies in its constructor and needs no facade. A module never runs a register it does not list, whatever the namespaces; a listed class that is not a register service, or a container with no hook manager, fails the boot. `FrameworkDefaults` binds `HookManager` to `HookManagerInterface` for every host when the id is not bound (FW-007); the composition binds no hook manager of its own, and a project binding wins.
- **Ports without a standalone default.** `EntitySourceRegistry` has no standalone default: the entity sources of autocomplete and picker fields belong to the application, so the application binds the registry in `config/services.php` or in a module. `CapabilitySourceInterface` has none, because only the application knows where the capabilities of a person are (FW-020, amendment of 2026-12-28). `HostComponentContextInterface` has none either and the composition takes no option for it: the standalone is not a host component, so there is no component identity to inject (FW-015). For each of them, `UnboundPortPass` fails the compile when a service that stays in the container needs the port, with a message that names the port and what needs it; when nothing needs it, nothing fails. A service that takes the port only when it is bound does not need it: the form validator checks the choice of a picker with the registry when there is one, and gets null when there is none (amendment of 2026-12-28).
- **Ownership.** A module class the discovery finds but the `modules` option does not name owns its namespace and is not enabled: its classes are removed with those of a disabled module. Two module classes in one namespace, one of them listed, are a `LogicException` that names both, because their classes cannot be told apart.
- **Modules.** Only the classes of the `modules` option. No directory is scanned for modules.

`tests/Architecture/SingleDiscoveryPointTest` fails on any `RecursiveDirectoryIterator` or `Finder` use in `src/` outside `ServiceDiscovery` and the cache warm-up.

### CORS

CORS has one implementation, the listener `Middag\Framework\Http\EventListener\CorsListener` (`onRequest` at `kernel.request` 250, `onResponse` at `kernel.response` -15, below the cache attribute listener at -10, as in the FW-001 event map); the header rules are its private `apply()`. The listener is part of the kernel factory of FW-001, so every host gets it; the composition only supplies the global policy.

- The optional PSR-15 edge of FW-001 gets CORS through the same kernel.
- Policy resolution for response headers: the `#[Cors]` of the action (method, then class by class up: the method that was replaced, a trait of it, the class) wins; otherwise the `cors` option; otherwise there is no policy.
- A preflight (`OPTIONS` with `Origin` and `Access-Control-Request-Method`) is answered with 204 on `kernel.request` (250). The route is matched by path and requested method, before authentication, so a preflight never needs a login. It is answered only when the matched route carries `#[Cors]`. Any other preflight is matched like any other method, usually a 405 with `Allow`, even when the `cors` option is set: the option only adds headers.
- Response headers are added on `kernel.response`, for every response, including 401, 403, 422, 429 and 500.
- A policy names the sites that may read the answer (`origins`). Without the list no other site reads it, and the wildcard is written on purpose (amendment of 2026-12-28: the default was the wildcard).
- A wildcard origin together with credentials is refused when the object is built, in the attribute and in the option.

### Console

`StandaloneApp::console()` returns a `Symfony\Component\Console\Application` that reads its commands from a `ContainerCommandLoader`. Commands are services tagged `console.command`, collected by Symfony's `AddConsoleCommandPass`, with `#[AsCommand]` autoconfigured. The application uses neither `add()` nor `addCommand()`, so the rename between 7.4 and 8.1 does not touch it.

It is `Runtime\Internal\StandaloneConsole` (`@internal`, amendment of 2026-12-28; until then it was Symfony's class), with two rules of its own:

- **A command called wrong ends with 2** (`Command::INVALID`), and one that fails while it works ends with 1. Whoever schedules a command tells the two apart: the first never passes by itself. Wrong is a name, an option or an argument that does not exist or is missing, and a value refused with the console's `InvalidArgumentException`. A `console.error` listener of the application may still choose another code.
- **With no terminal, a yes or no question receives no**, also when its default is yes: nobody read the question. The command then ends with 3 where it would end with 0, and the console names its `--yes` or `--force` (amendment of 2026-12-29): a schedule that reads 0 takes the work as done. A command that may run unattended has an option that confirms. The other questions keep their default. `SymfonyStyle` builds its own question helper, so the rule is in the input (`Runtime\Internal\UnattendedInput`), the one object that every question passes through.

The commands of Messenger and the Scheduler are Symfony's own classes, registered as they are: no subclass, no wrapper, no renamed command.

| Command | Class |
|---|---|
| `messenger:consume` | `ConsumeMessagesCommand` |
| `messenger:failed:show`, `messenger:failed:retry`, `messenger:failed:remove` | `FailedMessagesShowCommand`, `FailedMessagesRetryCommand`, `FailedMessagesRemoveCommand` |
| `messenger:setup-transports` | `SetupTransportsCommand` |
| `messenger:stats` | `StatsCommand` |
| `messenger:stop-workers` | `StopWorkersCommand` |
| `debug:scheduler` | the Scheduler `DebugCommand` |

The framework's own commands (the route and access listing of FW-020, log cleanup and `middag:rate-limiter:prune`) join the same loader. An application adds commands by writing a class with `#[AsCommand]` under `src/` or in a module.

The composition gives each `schedule://` transport the turn and the state of the `schedule` option (`Bus\Transport\ScheduleTransportFactory`, `@internal`, under Symfony's id `scheduler.messenger_transport_factory`). The scheduler transport `schedule://default` is always registered as the receiver `scheduler_default`, so `messenger:consume async scheduler_default` runs queue and schedule in one worker. `#[RecurringCommand]` declarations become the schedule provider of FW-008.

### Queue transport by DSN

- `transports` maps a name to a Messenger DSN. The DSN is resolved by Symfony's `TransportFactory` over the registered factories: `sync://`, `in-memory://`, `schedule://` and, when `symfony/doctrine-messenger` is installed, `doctrine://`. A module adds a factory by tagging a `TransportFactoryInterface` service `messenger.transport_factory`, which makes its DSN valid.
- A durable transport is `doctrine://default`, for example `['async' => 'doctrine://default?table_name=queue']`. The `default` connection is the DBAL connection built from `databaseUrl`. The framework's connection adapter wraps the native PDO of that same connection, so the queue table and the domain tables share one connection and one transaction scope.
- `auto_setup` defaults to `debug` and the DSN can override it. In production the table is created with `messenger:setup-transports`.
- Routing is by `#[AsMessage(transport:)]` (FW-008). A message with no transport is handled in the request.
- Retry and the failure transport are Symfony's (FW-008). The serializer and its stamp list are FW-008's.

### Security headers

`SecurityHeaders` is a final readonly value object:

```php
final readonly class SecurityHeaders
{
    public function __construct(
        public array $frameAncestors = ["'self'"],            // list<string>
        public ?string $referrerPolicy = 'strict-origin-when-cross-origin',
        public ?int $hstsMaxAge = 31536000,                   // seconds, null: no HSTS
        public ?bool $redirectToHttps = null,                 // null: in production
    ) {}
}
```

The listener sets, when the response does not already carry them:

- `X-Content-Type-Options: nosniff`, always;
- `Content-Security-Policy: frame-ancestors <list>`, always. It carries nothing else, so it cannot break inline scripts or styles;
- `X-Frame-Options: SAMEORIGIN` when the list is exactly `['self']`, `DENY` when it is exactly `['none']`, and no `X-Frame-Options` for any other list, because the CSP then governs;
- `Referrer-Policy`, when not null;
- `Strict-Transport-Security: max-age=<n>`, only when `Request::isSecure()` is true and `debug` is false, and never with `includeSubDomains` or `preload`.

In production, `staging` included, a request that came in clear is sent to the same address over https (amendment of 2026-12-29; until then only when the application asked): 301 for a read, and 308 for the rest. `redirectToHttps: false` turns it off, where the server in front already does it, and `true` turns it on in every environment. Behind a proxy that ends TLS, the scheme is what a proxy of `trustedProxies` says in `X-Forwarded-Proto`; one that is not declared there makes the redirect repeat.

### Rate limiter

- `RateLimitPolicy` is a final readonly value object: `int $limit = 120`, `string $interval = '1 minute'`. It builds a `symfony/rate-limiter` factory with the `sliding_window` policy.
- The listener runs on `kernel.request` (252), for the main request only. It comes before the work that costs: since the amendment of 2026-12-28 the providers of Inertia shared props, which may read the database, run after it (251), and a refused request runs none. The Inertia settings stay at 384, because a renderer may answer the 429 with an Inertia page. The key is `Request::getClientIp()`, or `unknown` when it is null, so it follows the trusted proxies. An IPv6 address is reduced to its /64 prefix (`IpUtils::anonymize($ip, 0, 8)`), so rotating the host part of an address does not create a new entry.
- Storage is `CacheStorage` over a `FilesystemAdapter` pool in `<projectDir>/var/cache/<environment>/pools/rate_limiter`, in every environment, tests included. A per-process adapter would forget the count between requests. All PHP workers on one machine share the pool. `FilesystemAdapter` deletes an expired entry only when it reads it, so the command `middag:rate-limiter:prune` calls `prune()` on the pool (`PruneableInterface`). The standalone tutorial documents it as a command to schedule.
- A refused request throws `TooManyRequestsHttpException` with the whole seconds until `RateLimit::getRetryAfter()` (a `DateTimeImmutable`), never less than 1. The error layer then returns 429 with `Retry-After`, in the same envelope as any other error, and the CORS listener adds its headers.
- The limit is global and per client. An application that needs a per-route limit builds its own factory from `symfony/rate-limiter` in a module.

### HTTP client, mailer and cache

- The only `Symfony\Contracts\HttpClient\HttpClientInterface` service is the standalone stack of `HttpClientFactory::create()` (FW-023): `GuardedHttpClient` with `DefaultDestinationGuard` over `HttpClient::create()`, with no retry decorator unless a module adds one. A PSR-18 `Psr18Client` is registered over it. There is no option to turn the guard off and no allow-list option (see Deliberate exceptions). The guarantees pass checks the chain from `HttpClientInterface` to that guarded client.
- The mailer is `symfony/mailer` on `mailerDsn`. The default `null://null` sends nothing, and leaves one warning in the log for each message (amendment of 2026-12-28; FW-023). Out of production every message goes to `mailSafeAddress`, or nowhere (amendment of 2026-12-29; FW-023).
- The cache is the PSR-16 and Cache Contracts layer of FW-023 over a `FilesystemAdapter` in `<projectDir>/var/cache/<environment>/pools/app`, and an `ArrayAdapter` in the `test` environment, as FW-023 sets. The namespace, translation resources and similar service settings are not options: an application changes them with a definition in `config/services.php` or in a module's `build()`.

### Logging and rendering

- `renderer` and `logger` are injected as synthetic services.
- The composition wraps the logger in `Middag\Framework\Logging\RedactingLogger`, a PSR-3 decorator that runs `SecretRedactorInterface::redact()` on the context of every record, and masks secrets in the message. The wrapper covers the injected logger and the default one. No log call that comes from the composition (kernel, error layer, worker, listeners) reaches a handler unredacted.
- The default logger is a Monolog logger with an error-log handler, at `Debug` level when `debug` is true and `Warning` otherwise. Its detailed log is the part `app` of `Logging\DebugSwitch` (FW-015, amendment of 2026-12-28): the command `middag:log:debug app --minutes=30` turns it on, for up to one hour. An injected logger keeps its own level.
- The logger chain is fixed, from the inside out: the injected or default Monolog logger, then `Logging\TraceLogger` (amendment of 2026-12-28), then `RedactingLogger`, then `Logging\FailSafeLogger`. FW-010 and FW-015 point here.
- **The failure of a log never stops who writes it (amendment of 2026-12-28).** `LoggerInterface` is the whole chain, `FailSafeLogger` included, so a service, a worker and a listener are protected as the kernel's `ErrorListener` already was. A channel of `LoggerFactory` has the same protection through Monolog's exception handler, and stays a Monolog logger. A line that cannot be written leaves a short one in the PHP error log, with its level and the class of the failure: never its text, which nobody could hide any more.
- `TraceLogger` adds one field, `_trace`, as the last one of the context: `requestId`, `version`, `environment` and `event`. The version is the option `version`; the environment is the one of the option as it was written, so `staging` is not logged as `prod`. A field of the application is never replaced. Where a person acts, it also has `actorId`, and `onBehalfOfId` when they act as another one (FW-015, amendment of 2026-12-28).
- With `version`, the first request or worker of another version than the last one writes the line `version_started`, at the level `warning`, so that the log of production has it. The copies that share `cache.app` write it once.
- The guarantees pass checks the chain from `LoggerInterface` to `RedactingLogger`, so a module or `config/services.php` cannot replace the logger with an unredacted one.
- A 500 shows no detail unless `debug` is true. A custom `renderer` must follow the same rule. The error envelope is the one of FW-010.

### Modules

`Middag\Framework\Kernel\Module\ModuleLoader` is a concrete `@api` class that implements `ModuleLoaderInterface`.

```php
final class ModuleLoader implements ModuleLoaderInterface
{
    /** @param list<class-string<AbstractModule>> $modules */
    public function __construct(array $modules);

    public function load(): void;                       // validate, instantiate, order
    public function getDefinitions(): array;            // the normalized rows of the interface
    /** @return list<ModuleInterface> modules in dependency order */
    public function applyTo(ContainerBuilder $container): array;
}
```

- The list is closed. A class must exist, be concrete and extend `AbstractModule`. A duplicate or a missing dependency (a name from `getDependencies()` that no listed module provides) is a `LogicException`. A dependency cycle is a `LogicException` that names the cycle. No directory is scanned.
- Modules are built with `new $class()`, with no constructor arguments. A module that needs a service reads it in `boot()` from the container it received in `register()`.
- Order is a stable topological sort over `getDependencies()`. Ties keep the order of the option. `getDefinitions()` returns `slug` (the module name, or the kebab-case short class name when empty), `group` `'standalone'`, `priority` equal to the position, and `hidden` false.
- A module whose `isEnabled()` is false is skipped: no extension, no `build()`, no boot. A module that depends on a skipped module is skipped too, as a missing dependency would leave it without the definitions it needs; it is not an error, so turning a module off turns off what depends on it. `ModuleLoader::enabled()` returns the enabled modules without composing them.
- **A module that is off says why (amendment of 2026-12-28).** The start that compiles the container writes one `warning` with the name of each module that is off and the reason: the text of `AbstractModule::whyDisabled()`, or the module that it needs and that is off. `ModuleLoader::off()` has the same answer for a host, which writes the line in its own log. It is no container parameter, because a host may refuse one that it does not know.
- `applyTo()` follows FW-022, Component composition, step by step: for each module, `registerExtension()` with `getContainerExtension()`, `loadFromExtension($alias, [])` when no configuration was given, then `build($container)`, and it writes the enabled classes, in order, to the container parameter `middag.modules` (`ModuleLoader::ENABLED_PARAMETER`). `register()` and `boot()` run after the compile on the modules that `ModuleLoader::modulesOf()` returns for that parameter, so a boot from the dumped container calls no `build()` and no `getContainerExtension()`, and follows the enabled list the container was compiled with.
- A pass that a module or the application registers to tag services for a framework pass uses a priority in the module window of FW-022, Component composition: 11 to 99 in `TYPE_BEFORE_OPTIMIZATION`. A pass outside the window is not seen by the framework's consumer passes.
- A module that registers a compiler pass and an extension has both applied in the compiled container. Its routes, controllers and hooks come from the single discovery over its directory.

## Amendment of 2026-12-06

`ModuleLoaderInterface` moves from `@experimental` to `@api` (FW-024 retired the experimental tier). `ModuleLoader` keeps its promise, and its rows satisfy the interface's five required keys (`class`, `slug`, `group`, `priority`, `hidden`). A host loader may add keys of its own, which the framework neither reads nor passes on.

## Symfony/Laravel reference

| Behaviour | Package (7.4 / 8.1) | 7.4 | 8.1 |
|---|---|---|---|
| Environment and debug are mandatory constructor arguments of the kernel | http-kernel v7.4.25 / dependency-injection v8.1.13 | HttpKernel `Kernel.php:87-90` | DI `Kernel/AbstractKernel.php:38-43` (the kernel moved to DI) |
| The set of bundles is a closed list returned by the kernel | http-kernel v7.4.25 / dependency-injection v8.1.13 | `KernelInterface.php:36`; `Kernel.php:364-374` | http-kernel `KernelInterface.php:32`; DI `Kernel/KernelTrait.php:98-114`, `:523-535` |
| Trusted proxies and hosts are static HttpFoundation state, with the header bit constants | http-foundation v7.4.25 / v8.1.13 | `Request.php:45-53`, `:619`, `:666` | `Request.php:45-53`, `:649`, `:696` |
| The getters cannot tell an empty value from one never set | http-foundation v7.4.25 / v8.1.13 | `Request.php:644`, `:654`, `:689` | `Request.php:674`, `:684`, `:719` |
| `PRIVATE_SUBNETS` replaces a keyword in the proxy list | http-foundation v7.4.25 / v8.1.13 | `Request.php:630` | `Request.php:660` |
| The kernel applies both settings once, at boot, with a default header set | http-kernel v7.4.25 / v8.1.13 | `Kernel.php:789`, `:809`, `:812` | `Kernel.php:276`, `:296`, `:299` |
| Option names `trusted_hosts`, `trusted_proxies`, `trusted_headers` | framework-bundle v7.4.24 / v8.1.12 | `Configuration.php:125-137`; `FrameworkExtension.php:408-415` | `Configuration.php:125-137`; `FrameworkExtension.php:368-375` |
| `isSecure()` and `getClientIp()` follow the trusted proxies | http-foundation v7.4.25 / v8.1.13 | `Request.php:886`, `:1178` | `Request.php:886`, `:1178` |
| Host validation listener at priority 256 | http-kernel v7.4.25 / v8.1.13 | `EventListener/ValidateRequestListener.php:30-42`, `:47-48` | same lines |
| Session listener at 128 on request and -1000 on response; router at 32 | http-kernel v7.4.25 / v8.1.13 | `AbstractSessionListener.php:273-275`; `RouterListener.php:209` | same lines |
| `removeCspHeader` at -128 on the debug error page | http-kernel v7.4.25 / v8.1.13 | `ErrorListener.php:125-130`, `:153-158` | same lines |
| Listener priority through tags and `addListener()` | event-dispatcher v7.4.17 / v8.1.5 | `DependencyInjection/RegisterListenersPass.php:88`, `:111`; `EventDispatcher.php:126` | `RegisterListenersPass.php:107`, `:130`; `EventDispatcher.php:126` |
| `PhpDumper` refuses an object or resource parameter | dependency-injection v7.4.25 / v8.1.13 | `Dumper/PhpDumper.php:2050` | `Dumper/PhpDumper.php:2085` |
| IPv6 address anonymized to its /64 prefix (8 bytes removed by default) | http-foundation v7.4.25 / v8.1.13 | `IpUtils.php:239` | `IpUtils.php:239` |
| Filesystem pool prunes expired entries on demand | cache v7.4.25 / v8.1.13 | `PruneableInterface.php:19`; `Traits/FilesystemTrait.php:29` | same lines |
| Cookie flags and SameSite values | http-foundation v7.4.25 / v8.1.13 | `Cookie.php:21-23`, `:120` | `Cookie.php:21-23`, `:120` |
| `cookie_secure` set to `auto` is not forced into the ini | http-foundation v7.4.25 / v8.1.13 | `Session/Storage/NativeSessionStorage.php:343` | `NativeSessionStorage.php:324` |
| Routes come from services tagged `routing.controller` | routing v7.4.24 / v8.1.12 | `DependencyInjection/RoutingControllerPass.php:33`; `Loader/AttributeServicesLoader.php:22-41` | same lines |
| `#[Route]` and `#[AsController]` autoconfigure the controller tags | framework-bundle v7.4.24 / v8.1.12 | `DependencyInjection/FrameworkExtension.php:831-836` | `FrameworkExtension.php:748-753` |
| Console reads commands through a command loader | console v7.4.24 / v8.1.12 | `Application.php:114`; `CommandLoader/ContainerCommandLoader.php:23`; `DependencyInjection/AddConsoleCommandPass.php:33` | `Application.php:137`; `ContainerCommandLoader.php:23`; `AddConsoleCommandPass.php:34` |
| `Application::add()` exists in 7.4 and is gone in 8.1; `addCommand()` replaces it | console v7.4.24 / v8.1.12 | `Application.php:557`, `:570` | `Application.php:592` (`add()` absent) |
| Messenger commands | messenger v7.4.24 / v8.1.12 | `Command/ConsumeMessagesCommand.php:42`, `:50`; `FailedMessagesShowCommand.php:29`; `FailedMessagesRetryCommand.php:41`; `FailedMessagesRemoveCommand.php:27`; `SetupTransportsCommand.php:28`; `StatsCommand.php:31`; `StopWorkersCommand.php:25` | `ConsumeMessagesCommand.php:42`, `:50`; `FailedMessagesShowCommand.php:29`; `FailedMessagesRetryCommand.php:40`; `FailedMessagesRemoveCommand.php:27`; `SetupTransportsCommand.php:28`; `StatsCommand.php:31`; `StopWorkersCommand.php:25` |
| Scheduler debug command and the `schedule://` transport | scheduler v7.4.24 / v8.1.12 | `Command/DebugCommand.php:31`, `:36`; `Messenger/SchedulerTransportFactory.php:34`, `:52` | same lines |
| Transport chosen by DSN | messenger v7.4.24 / v8.1.12; doctrine-messenger v7.4.24 / v8.1.12 | `Transport/TransportFactory.php:32`; `Transport/InMemory/InMemoryTransportFactory.php:44`; `Transport/Sync/SyncTransportFactory.php:36`; doctrine `Transport/DoctrineTransportFactory.php:58` | `TransportFactory.php:32`; `InMemoryTransportFactory.php:44`; `SyncTransportFactory.php:36`; `DoctrineTransportFactory.php:65` |
| Sliding-window limiter from a factory, cache storage, `RateLimit` result | rate-limiter v7.4.24 / v8.1.12 | `RateLimiterFactory.php:31`, `:42`, `:56-80`; `Policy/SlidingWindowLimiter.php:119`; `RateLimit.php:29`, `:48`; `Storage/CacheStorage.php:20` | same lines |
| 429 exception with `Retry-After` | http-kernel v7.4.25 / v8.1.13 | `Exception/TooManyRequestsHttpException.php:24-30` | same lines |
| SSRF guard: blocks private ranges by default; the allow-list argument exists only in 8.1 | http-client v7.4.25 / v8.1.13 | `NoPrivateNetworkHttpClient.php:51`, `:89`, `:271` | `NoPrivateNetworkHttpClient.php:52` (with `$allowList`), `:84`, `:188-192` |
| `null://` mailer transport | mailer v7.4.24 / v8.1.12 | `Transport/NullTransportFactory.php:23` | same line |
| Filesystem cache adapter | cache v7.4.25 / v8.1.13 | `Adapter/FilesystemAdapter.php:23` | same line |
| `handle()` and `terminate()` of the kernel | http-kernel v7.4.25 / v8.1.13 | `HttpKernel.php:70`, `:111` | `HttpKernel.php:73`, `:114` |
| Laravel: one entry point that assembles the application | laravel/framework v13.45.0 | `Illuminate/Foundation/Application.php:242` (`configure()`) | n/a |
| Laravel: CORS in one middleware | laravel/framework v13.45.0 | `Illuminate/Http/Middleware/HandleCors.php:52-80` | n/a |
| Laravel: trusted proxies (`*` trusts the caller) and trusted hosts | laravel/framework v13.45.0 | `Http/Middleware/TrustProxies.php:67`, `:82`; `TrustHosts.php:46`, `:77`; `Foundation/Configuration/Middleware.php:740`, `:756` | n/a |
| Laravel: the XSRF cookie is added to a reading (GET) response | laravel/framework v13.45.0 | `Foundation/Http/Middleware/PreventRequestForgery.php:95-111`, `:203`, `:219` | n/a |
| Laravel: throttle with `Retry-After` and `X-RateLimit-*` | laravel/framework v13.45.0 | `Routing/Middleware/ThrottleRequests.php:85`, `:244`, `:309-314` | n/a |

Differences between 7.4 and 8.1 that shape this ADR:

- the kernel moved from HttpKernel to the DI package, so the composition does not extend a Symfony kernel class;
- `Application::add()` is gone in 8.1, so commands load through the command loader;
- `NoPrivateNetworkHttpClient` takes an allow-list only in 8.1, so the composition exposes none;
- the session, router, host-validation and error listeners keep the same priorities in both.

## Deliberate exceptions

- **A class, not a kernel.** Symfony's kernel is a base class an application extends. Here the class is final and takes typed options, because an inheritable kernel would let an application replace the listener order, and the order carries the security guarantees. Extension goes through modules and `config/services.php`.
- **No options array.** Laravel and Symfony take configuration arrays or files. A free array lets a typo disable a guarantee silently. Typed parameters fail at the call.
- **Debug has a default, and it is off.** Symfony's kernel requires it. Here who says nothing gets the safe value (amendment of 2026-12-29), and there is no environment-variable fallback.
- **No wildcard trusted proxy.** Laravel's `TrustProxies` accepts `*`, and Symfony accepts `REMOTE_ADDR`. Both trust whoever connects and let a client spoof its address and the scheme. The composition refuses them.
- **Trusted hosts are required when debug is off.** Symfony and Laravel leave host validation off by default. A standalone application has no other layer in front of it, so the composition makes the choice explicit. This is a default the framework adds beyond Symfony and Laravel.
- **Static state for proxies and hosts.** `Request::setTrustedProxies()` and `setTrustedHosts()` are process-wide in HttpFoundation. The composition sets them once and refuses a conflicting second call. This is a bounded use of statics under FW-016.
- **Rate limit on by default.** The default policy is 120 requests per minute per client IP. Symfony and Laravel ship no global limit. A standalone application has no gateway in front, so the limit is on, and `rateLimit: null` turns it off visibly.
- **One global rate limit.** Laravel's `ThrottleRequests` is per route and also sends `X-RateLimit-Limit` and `X-RateLimit-Remaining`. The composition sets one global policy per client and sends only `Retry-After`. There is no lock factory, so the count is approximate under concurrent workers. A per-route limit is the application's own `symfony/rate-limiter` factory.
- **No allow-list for the SSRF guard.** Symfony 8.1 accepts one in `NoPrivateNetworkHttpClient`, 7.4 does not. A composition option that works on one line only would not be portable across the supported range. An application that needs to reach an internal host builds a client for it, which names that host in the call: `HttpClientFactory::create(internalHost: ...)` (amendment of 2026-12-28; FW-023).
- **Only the listed Symfony commands, as they are.** The composition does not wrap or rename them. The scheduler worker is `messenger:consume` on `scheduler_default`, as in Symfony.
- **`in-memory://` is refused in `prod`.** It loses every message at the end of the process.
- **`sync://` is refused in `prod` as the failure transport of a queue.** It runs the failed message again on the spot and keeps nothing, so a second failure loses it. An application whose transports are all `sync://` has no queue and is accepted. **Outside `prod`, the console writes one warning** (amendment of 2026-12-28) for each queue that keeps its work and whose failure transport is `sync://` or `in-memory://`; the start is not refused, and a request says nothing. The check reads the options: `DurableFailureTransports` is for the compile of a host adapter.
- **Preflight is answered only for a route with `#[Cors]`.** A preflight to any other route is a normal request, usually a 405, even with a global `cors` option, which only adds headers. The browser then blocks the cross-origin call, which is the intended result.
- **A public page opens no session (2026-12-28).** A visitor with no session gets no token and no cookie on a public page, with or without an authenticator, and its form is protected by the origin of the request (FW-021). Laravel starts the session and adds its cookie to every reading response. The test `CsrfTokenShareListenerTest` fixes it.
- **The `XSRF-TOKEN` cookie is not `HttpOnly`.** The front end must read it (FW-021). It still gets `Secure`, `SameSite` and `Path` from the cookie options.
- **Module names keep the framework's own.** `AbstractModule` and `ModuleLoader`, not `Bundle` and `Kernel::registerBundles()`. FW-022 explains why. `ModuleLoader` takes a closed list because a standalone application has no module directory to scan.
- **`ModuleLoader` is `@api`, and so is `ModuleLoaderInterface` since the amendment of 2026-12-06 (FW-024).** The class promises its constructor and `applyTo()`. Up to 2.0.0-rc.13 the interface was `@experimental` and its row shape was not promised to other implementers. The amendment promises five required keys and an open remainder.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| `create()` takes exactly the documented options (`flashBag` included); no array of free options; `projectDir` and `authenticator` are required, `debug` is off and a route with no mark is closed by default | `tests/Runtime/StandaloneCompositionTest` (`options`) | coded |
| `RequireLogin` with `NoAuthenticator::None` fails; `Public` with an authenticator fails; `#[Auth]` route with `None` fails naming route and class | `tests/Runtime/StandaloneCompositionTest` (`access`) | coded |
| The verifier, `CsrfTokenShareListener`, `XsrfCookieListener` and their guarantee entries all follow `StandaloneApp::csrfEnabled()`, which is true with an authenticator and with `NoAuthenticator::None` | `tests/Runtime/StandaloneCompositionTest` (`csrfFollowsOneCondition`) | coded |
| An app without an authenticator and with a session refuses a POST without a token with 403 `csrf_token_mismatch` | `tests/Integration/CsrfWithoutAuthenticatorTest` | coded |
| `authenticator: SessionAuthenticator::class` logs in through the composition's session, a route without `#[Auth]` is 401 before the login, the login rotates the CSRF token; a class-string that is not a concrete authenticator fails | `tests/Integration/StandaloneSessionAuthenticatorTest` | coded |
| `terminate()` runs the reset listener: a shared prop set in one request is gone in the next | `tests/Runtime/StandaloneCompositionTest` (`terminateResetsRequestState`) | coded |
| `StandaloneRuntime` does not exist; the worker is `messenger:consume` | `tests/Runtime/StandaloneConsoleTest` (`noStandaloneRuntime`) | coded |
| The environment is said with a known name, by the option or by a variable, and production does not start with `debug` on; staging may (amendment of 2026-12-28) | `tests/Runtime/StandaloneEnvironmentTest` (`theEnvironmentIsSaidWithAKnownNameAndProductionHasNoDetails`, `aStagingEnvironmentIsBuiltAsProductionAndIsNotTheProduction`) | coded |
| The error of a command is shown with what looks like a secret hidden, by the redactor of the log (amendment of 2026-12-28) | `tests/Runtime/StandaloneConsoleRulesTest` (`theErrorOfACommandHidesOnlyTheSecret`) | coded |
| Every route is read when the container is compiled, and the start names each one that cannot work, also when the pages before it in the table answered (amendment of 2026-12-28) | `tests/Runtime/StandaloneRouteTableTest` | coded |
| Every wrong option is told in one error, and an empty value counts as not given (amendment of 2026-12-28) | `tests/Kernel/StartErrorsTest` (`everyWrongOptionIsToldInOneError`, `oneErrorIsThrownAsItIs`) | coded |
| Listener table: events, priorities and the order session, flash, access gate (CSRF inside it), token share | `tests/Runtime/StandaloneCompositionTest` (`listenerOrder`) | coded |
| A module that removes, re-prioritises or replaces the class of a guaranteed listener fails the compile; the CSRF entries follow `middag.standalone.csrf_enabled` | `tests/Runtime/GuaranteesPassTest` | coded |
| With the `inertia` option the listener writes the configured Inertia settings on the main request; without it no listener is registered and an `InertiaResponse` throws | `tests/Runtime/StandaloneInertiaTest` (`theStandaloneListenerWritesTheConfiguredInertiaSettings`, `withoutTheOptionAnInertiaResponseThrows`) | coded |
| A decorator chain that drops the guarded client of FW-023, or a logger chain that drops `RedactingLogger`, fails the compile; a decorator over either is accepted | `tests/Runtime/GuaranteesPassTest` (`httpClientAndLoggerChains`) | coded |
| A listener outside `Middag\Framework\` at priority 64 or above on `kernel.controller` fails the compile | `tests/Http/DependencyInjection/ReservedListenerPriorityPassTest` | coded |
| Cookie object: always `HttpOnly`, `secure` null follows the request, `none` needs `secure: true`, `XSRF-TOKEN` shares the options | `tests/Runtime/SessionCookieOptionsTest` | coded |
| Trusted proxies and hosts: wildcard refused, hosts required without debug, conflicting second app refused through the `Request` getters, an empty current value counts as unset | `tests/Runtime/TrustedNetworkOptionsTest` | coded |
| Behind a trusted proxy `isSecure()` is true; behind an untrusted one `X-Forwarded-Proto` is ignored; untrusted `Host` is a 400 | `tests/Integration/StandaloneAppHttpTest` (`proxy`) | coded |
| With an authenticator: POST without CSRF is 403 with the code; cookie flags; 500 without detail; route without `#[Auth]` asks for login. With `None`: public routes only, and a POST without a token is 403 as well | `tests/Integration/StandaloneAppHttpTest` (`defaults`) | coded |
| `X-Content-Type-Options: nosniff`, `frame-ancestors`, `X-Frame-Options`, HSTS only on a secure non-debug request, no overwrite | `tests/Http/EventListener/SecurityHeadersListenerTest` | coded |
| 429 with `Retry-After` after the limit; key follows the trusted client IP; two addresses in one IPv6 /64 share a key; `null` turns it off | `tests/Http/EventListener/RateLimitListenerTest`, `tests/Runtime/StandaloneCompositionTest` (`aNullRateLimitTurnsTheListenerOff`) | coded |
| `middag:rate-limiter:prune` deletes the expired entries of the pool | `tests/Runtime/RateLimiterPruneCommandTest` | coded |
| One CORS implementation; policy order route then global; preflight 204 only on a route with `#[Cors]`; the global option adds headers and never answers a preflight; headers on 401, 422, 429 and 500 | `tests/Http/EventListener/CorsListenerTest`, `tests/Runtime/StandaloneCompositionTest` (`theGlobalCorsOptionAddsHeadersEndToEndAndNeverAnswersAPreflight`) | coded |
| CORS header rules of `CorsListener` (origin echo, `Vary`, wildcard with credentials refused) | `tests/Http/CorsHeaderApplierTest` | coded |
| No second CORS code path in `src/` | `tests/Architecture/SingleCorsImplementationTest` | coded |
| Only `ServiceDiscovery` scans directories; routes come from `routing.controller` services; a module directory inside `src/` is registered once | `tests/Architecture/SingleDiscoveryPointTest`, `tests/Runtime/StandaloneModuleOwnershipTest` (`eachHookRunsOnceFromTheModuleThatOwnsIt`) | coded |
| Console lists the Messenger and Scheduler commands, each the exact Symfony class | `tests/Runtime/StandaloneConsoleTest` | coded |
| A command called wrong ends with 2 and one that fails ends with 1; with no terminal a yes or no question receives no and the command ends with 3, and the other questions keep their default | `tests/Runtime/StandaloneConsoleRulesTest` | coded |
| Outside prod, a failure transport that keeps nothing gives one warning in the console | `tests/Runtime/StandaloneTransportsTest` (`outsideProdAPlaceForFailuresThatKeepsNothingIsToldOnce`) | coded |
| Transports: DSN resolution, failure transport required, `in-memory://` refused in prod, `sync://` refused in prod as the failure transport of a queue, `doctrine://` needs `databaseUrl` and the packages | `tests/Runtime/StandaloneTransportsTest` (`aRefusedQueueOptionFailsEarly`, `aSyncFailureTransportThatNoQueueUsesInProdCompiles`) | coded |
| The only `HttpClientInterface` is the guarded one: loopback and metadata addresses refused | `tests/Kernel/InfrastructureBindingsTest` (`theStandaloneHttpClientIsTheGuardedStack`), `tests/Http/Client/HttpClientSsrfTest`, `tests/Http/Client/DefaultDestinationGuardTest` | coded |
| Injected logger gets records with `password` and `token` redacted, on every composition log path | `tests/Runtime/ComposedLoggerRedactionTest` | coded |
| A 5xx through the composed kernel logs a record redacted by `SecretRedactorInterface`, and the trace carries no argument values | `tests/Http/EventListener/ErrorListenerRedactionTest`, `tests/Runtime/ComposedLoggerRedactionTest` (`theKernelErrorPathReachesTheInjectedLoggerRedacted`), `tests/Logging/RedactingLoggerTest` (`theTraceOfTheExceptionAndOfEachPreviousLosesItsArguments`) | coded |
| In production a request in clear is sent to https, and only a trusted proxy says that it was encrypted (amendment of 2026-12-29) | `tests/Integration/StandaloneAppHttpTest` (`inProductionARequestInClearGoesToHttps`), `tests/Runtime/SecurityHeadersTest` | coded |
| Redacting logger decorator | `tests/Logging/RedactingLoggerTest` | coded |
| The detailed log of the default logger is on only while somebody turned it on, for up to one hour, and another process sees it | `tests/Runtime/StandaloneDebugLogTest`, `tests/Logging/DebugSwitchTest` | coded |
| The answer and the lines of a request have one id; the version and the environment are the ones the application said; a new version leaves one mark | `tests/Runtime/StandaloneRequestIdTest`, `tests/Logging/LogTraceTest` | coded |
| A line says the id of who acted and in whose name, in a request and in the work of a message, and writing it opens no session and ends none | `tests/Runtime/StandaloneActingUserTest`, `tests/Http/Auth/ActingUserTest` | coded |
| A value that throws while it is written becomes `[unreadable]`, the line is written once and the caller gets no exception, in the redacting logger, the fallback logger and the formatter of a channel; a failure of the logger itself still leaves `RedactingLogger` | `tests/Logging/UnreadableValueInALogTest` | coded |
| A logger that fails stops neither a service, nor the kernel, nor a channel, and leaves a short line with no text of the record (amendment of 2026-12-28) | `tests/Logging/FailSafeLoggerTest`, `tests/Logging/LoggerFactoryTest` (`aChannelThatFailsStopsNobody`), `tests/Runtime/StandaloneFailingLoggerTest` | coded |
| Redaction of a Monolog record context (the processor the default logger can share) | `tests/Logging/RedactionProcessorTest` | coded |
| `ModuleLoader`: closed list validation, dependency order, cycle, missing dependency, duplicate name, disabled module, module whose dependency is disabled, enabled list in `middag.modules` | `tests/Runtime/ModuleLoaderTest` | coded |
| A disabled module has no route, command or service; an unlisted module below a listed one does not load; each hook register runs once, from the module that lists it, and a parent and a nested module never run each other's; two modules in one namespace are refused; a boot from the dump calls no `build()` | `tests/Runtime/StandaloneModuleOwnershipTest`, `tests/Kernel/Module/AbstractModuleTest` | coded |
| The cache and rate limiter pools are seeded by the project directory and the environment | `tests/Runtime/StandaloneCacheSeedTest` (`theCacheAndTheRateLimiterPoolAreSeededByTheProject`) | coded |
| A module's extension and compiler pass are both applied in the compiled container; its route answers | `tests/Runtime/StandaloneModuleCompositionTest` | coded |
| Dumped container equals the in-memory one with synthetic options; changed option, new cache key | `tests/Kernel/CachedContainerParityTest` (`aSyntheticServiceIsSetOnTheDumpedContainer`, `theDumpedContainerHasTheSamePublicIdsAndServicesAsTheCompiledOne`, FW-012), `tests/Runtime/StandaloneCompositionTest` (`dumpHoldsNoObjectAndNoDsn`) | coded |
| The dump holds only scalar parameters, a changed field of a value object changes the cache key, and the dumped container file holds no DSN | `tests/Runtime/StandaloneCompositionTest` (`dumpHoldsNoObjectAndNoDsn`) | coded |
| No transport DSN in the dump: a DSN with a credential, given as a string or in `TransportOptions`, is absent from every file under `var/` and the transport works, also from the dumped file on the next boot; `%%` reads as `%`, and an escaped percent-encoding (`%%C3%%A7`) is no reference; an `%env()%` or `%parameter%` DSN, alone or after a literal scheme, stays a reference the container resolves; literal text beside a reference is refused naming only the scheme; the compile checks of FW-008 still read the serializer of a transport built from the boot's DSN | `tests/Runtime/StandaloneTransportDsnDumpTest` | coded |
| A module pass at priority 11 that tags a controller is seen by `AccessConfigurationPass` | `tests/Runtime/ModuleLoaderTest` (`modulePassTagsAreSeenByFrameworkPasses`) | coded |
| A module pass at 11 or 99 is seen by `ControllerLocatorPass` and `RecurringCommandPass` whether it is registered before or after them; registered after them, a pass at 10 is not seen by `RecurringCommandPass` and a pass at 0 by neither | `tests/Kernel/Module/ModuleCompositionTest` (`modulePassPriorityWindow`) | coded |
| `CsrfTokenShareListener` opens no session on a public page for a visitor without one | `tests/Http/Security/CsrfTokenShareListenerTest` (`aPublicPageOpensNoSessionForAVisitorWithoutOne`) | coded |
| `UrlGeneratorInterface` is Symfony's `UrlGenerator` over the compiled routes and the current request context: `redirectToRoute()` and an absolute `generateUrl()` work | `tests/Runtime/StandaloneUrlGeneratorTest` | coded |
| The project's `config/services.php` wins over the composition's replaceable defaults (mailer transport, logger still redacted); the `logger` option and a project logger together are refused | `tests/Runtime/StandaloneProjectConfigTest` | coded |
| The entity type registry is filled from the discovered `#[EntityType]` models and `EntityTypeInterface` services | `tests/Runtime/StandaloneEntityTypesTest` | coded |
| A model class marked `#[Exclude]` with `#[EntityType]` is registered without becoming a service, and its reflection is tracked for the container cache; a class excluded by a glob stays out; two `#[EntityType]` classes with the same key fail the compile | `tests/Runtime/EntityTypePassTest` | coded |
| With the mock session in `test`, a replayed session cookie carries the flash and the errors of a redirect to the next request | `tests/Runtime/StandaloneTestSessionTest` | coded |
| The ports with a promised default resolve to it (`ConfigResolverInterface`, `MaintenanceGateInterface`, `FilesystemInterface`, `SignatureVerifierInterface`, and `HookManagerInterface` from `FrameworkDefaults`); an unbound port without one (`HostComponentContextInterface`, `EntitySourceRegistry`, `CapabilitySourceInterface`) fails the compile naming the port only when a service needs it | `tests/Runtime/StandalonePortsTest` | coded |
| `MockArraySessionStorage` only in `test`; `handle()` on the CLI SAPI in another environment throws | `tests/Runtime/StandaloneCompositionTest` (`sessionStorageByEnvironment`) | coded |
| `container()` exposes only host entries and facade accessors; `HostVisibilityPass` is the only caller of `setPublic(true)` | `tests/Runtime/StandaloneCompositionTest` (`hostEntriesOnly`), `tests/Architecture/SetPublicOnlyInHostVisibilityPassTest` | coded |
| Without `databaseUrl` and without `doctrine/dbal` the composition compiles, serves a request and runs its console, and no Doctrine DBAL class is loaded | `tests/Runtime/StandaloneWithoutDbalTest` (`aCompositionWithoutADatabaseUrlNeverLoadsDoctrineDbal`) | coded |
| README hello world runs in CI against `tests/Fixtures/App`: `GET /` answers 200 | `tests/Integration/ReadmeHelloWorldTest` | coded |
| A `MIDDAG_ENV` or `APP_ENV` signal that names another environment than the composition is refused before anything is composed, with no hint left behind; an agreeing or absent signal is accepted, and `kernel.environment`, `Environment::getEnvironment()` and the test-services locator agree | tests/Runtime/StandaloneEnvironmentTest | coded |

## Consumer impact

- **middag-io/moodle:**
  - it does not use `StandaloneApp`; nothing changes in how it boots;
  - `CorsListener` comes with the kernel factory, so `#[Cors]` behaves the same in Moodle;
  - it keeps its own route loader, which decorates the framework's loader; the single discovery point of this ADR is the standalone composition's;
  - its module loader keeps implementing `ModuleLoaderInterface`, which is `@api` since the amendment of 2026-12-06: each row carries the five required keys, and extra keys stay its own.
- **middag-io/wordpress:**
  - it does not use `StandaloneApp`;
  - the same `CorsListener` as Moodle;
  - `AbstractModule` does not scan for `*Controller` and `*Hooks` files, so its modules rely on the discovery of FW-022, the `middag.hook_register` tag and the `HOOKS` list of each module.
- **Demo:**
  - the standalone shell replaces its hand-built wiring with one `StandaloneApp::create()` call and a `public/index.php` that calls `run()`;
  - its Inertia setup moves from static calls at boot to the `inertia` option, and its own configuration listener is removed;
  - the shell supplies the authenticator, the `User` and the database URL, and lists its modules in `modules`;
  - `domain/` is untouched: it uses attributes and services only;
  - it adds a `bin/console` that calls `console()->run()` and runs a worker with `messenger:consume async scheduler_default`;
  - its end-to-end suite covers denied access, CSRF 403, the queue and a scheduled task against this composition.
- **Boilerplates:**
  - the Moodle and WordPress boilerplates are not affected beyond the `CorsListener` above;
  - the README quickstart is the executable hello world of this class, and `tests/Fixtures/App` is its fixture;
  - a standalone quickstart passes `authenticator` or `NoAuthenticator::None` explicitly, `accessDefault` where nobody signs in, and shows `trustedHosts` for production.
