---
title: 'Hosts are ADAPTERS of framework ports'
status: accepted
date: 2026-11-04
last-updated: 2026-12-29
lang: en
domains: [framework, adapters, portability]
deciders: [leadership]
decision: 'Hosts enter only through adapters that implement framework ports (a Symfony contract where one fits); every port has an OSS default or is on a closed list of ports that the composition or the host binds; the consumer owns the composition root and injects identity; defaults carry no plugin name.'
related: [FW-001, FW-002, FW-004, FW-007, FW-008, FW-009, FW-011, FW-014, FW-016, FW-017, FW-018, FW-021, FW-022, FW-023, FW-024, FW-025, middag-php-moodle:MDL-001, middag-php-wordpress:WP-002, middag-php-wordpress:WP-003]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/bridge-contracts.md]
---

# FW-015: Hosts are ADAPTERS of framework ports

## Context

The same domain code has to run inside Moodle, inside WordPress and on a plain PHP host. Each host has its own database API, users and capabilities, configuration, translation, mail, file storage, session, log destination and error reporting. The domain must not see any of them, and more than one plugin may share a host process. The question is how a host enters the code.

The options that fail:

- a `framework/moodle/` subtree inside the framework, with a whitelist of host calls it may make;
- host calls spread through framework and domain code behind runtime checks;
- adapters that also carry component infrastructure and component wiring;
- defaults that carry a component's own identity, such as its names and prefixes.

The decision below avoids all four.

## Decision

### Ports and adapters

- Every host capability the framework needs is a **port**: an interface the framework defines, or a Symfony contract when one does the job (mail transport, translator, cache adapter, HTTP client, session storage, password hasher).
- A host enters only through a separate OSS adapter package that implements those ports. The framework has no adapter directory and never names a host namespace or calls a host function.
- Every port has a working OSS default, so the same code runs standalone with no adapter, or it is on a closed list of ports that the composition or the host binds. The list is the one in FW-024: the authenticator with its capability checker, which the composition passes in (FW-020); the CSRF token verifier (FW-021); the host session storage (FW-021); the class B ports and `ServiceLoaderInterface`, which need a host by nature (a transaction manager over the host database); and the bootstrap and the component context, which the consumer's composition root supplies. A port on the list has no default, and the framework works without the ones that are optional. Two defaults follow an option instead of the bare composition: the database ports follow `databaseUrl`, and the profile collector is bound only when profiling is on, because its binding is what turns profiling on.
- Adapters supply implementations, not component wiring. An adapter never imports proprietary code.
- When a Symfony contract is the port, the adapter promise falls on the part a host writes: the mail **transport**, the **translator**, the cache **adapter**, the HTTP client **decorator** and the session **storage**. The framework builds the rest (the `Mailer`, the PSR-16 view of the cache, the PSR-18 client) from them.
- The five port classes (A to E) and what each promises are in FW-024. Since the amendment of 2026-12-06 no type is `@experimental`. The kit that proves an adapter implements a port is in FW-024 too.

### Composition root and identity

- The consumer, a plugin or an application, owns the composition root and decides what to bind. The host-facing libraries ship no composition root. `Middag\Framework\Runtime\StandaloneApp` is the one standalone composition, with closed options (FW-025), and it is optional.
- Component identity (name, version, base path, prefixes) reaches the libraries only through `HostComponentContextInterface`, injected by the consumer. The process-wide `HostContext` slot models one component per process, which only the standalone runtime has, and no library reads it (FW-016). Every host plugin boots its own kernel and injects its own context, on Moodle and on WordPress, and never reads the slot. A static host entry point takes the context from the container of its plugin's kernel.
- Framework and adapter defaults stay neutral. A default may carry only a name the framework owns: the reserved `_middag_` prefix of its internal keys (session, request attributes, schema table), the `middag.` namespace of its container ids (tags, locators and parameters, and the `.middag.facade.inner.` decorator ids), the `middag_profiling` middleware id (FW-008), the environment variable `MIDDAG_ENV`, and three framework protocol names: the problem type prefix `urn:middag:error:`, the `middag:*` console command namespace and the response header `X-Middag-Accepted` (FW-006), which the client reads. It never carries the name of a consumer plugin, a plugin, a customer or a brand. Where a default needs a name, it is `app`, or a framework-neutral word (`core`, `system`, `framework`). The fallback error-log logger's channel is `app`.

### Logging and observability

Logging and observability are ports like any other. Each has an OSS default and none is required of an adapter:

| Port | OSS default |
|---|---|
| `ActorResolverInterface` | `NullActorResolver` |
| `OriginResolverInterface` | `NullOriginResolver` |
| `SecretRedactorInterface` | `DefaultSecretRedactor` |
| `ErrorReporterInterface` | `NullErrorReporter` (`SentryErrorReporter` when the consumer installs `sentry/sentry`) |
| `ProfileCollectorInterface` | `ProfileCollector` |
| PSR-3 `LoggerInterface` | in `StandaloneApp`, the logger chain of FW-025 (Monolog error-log logger, then `TraceLogger`, then `RedactingLogger`, then `FailSafeLogger` for the kernel `ErrorListener`, FW-010); outside `StandaloneApp`, `LoggerFactory` (a rotating file per module and channel) and `ErrorLogFallbackLogger` when nothing is bound |

`DefaultSecretRedactor` also hides the e-mail and the phone of a person, by the name of the field (amendment of 2026-12-28). It names no national document, because the framework knows no country: the application or the adapter gives the names, and the patterns of the numbers inside a text, to its constructor. In the message of a line that is not a fixed name, in the one of an exception and of each previous one, and in what an object says of itself as a text, an e-mail address and a phone that starts with `+` are hidden by their shape. In every text, so are what follows the `?` of an address (with a space inside, up to its last `&name=`, or up to the quote that closes it; the words after a space in the last parameter of an address with no quotes are not told from the sentence), and a word with letters and digits after `key` or `token` (amendment of 2026-12-29).

`NullOriginResolver` says the way in: `web`, `rest`, `task`, `cron` or `cli`. The network address of who asked is data of a person, so no default writes it: an application that needs it binds a resolver of its own, and says for how long its log is kept (amendment of 2026-12-29).

Each line also says the id of the request, the version and the environment of the application, and the name of the event (`Logging\LogTrace`, amendment of 2026-12-28). A host adapter says the version and the environment in the parameters `middag.version` and `middag.environment`; one that does not know leaves `unknown`, so a copy of a site is never taken for production. A host that binds its own logger adds them with `TraceLogger`, inside its `RedactingLogger`. The new data comes at the end of the line, and what is before it does not change, because tools read the line with a fixed pattern. A field of the code named `level`, `requestId`, `version` or `environment` leaves the line, because these names are of the trace (amendment of 2026-12-29).

The same end of the line says who acted, as `actorId`, and, when a person acts as another one, in whose name, as `onBehalfOfId` (amendment of 2026-12-28). They are ids of the application, never a name. The answer comes from the `UserContextResolverInterface` that the bus already asks, `getImpersonation()` included, and, while a message is handled and while its failure is told, from the context of that message. The actor at the beginning of the line stays the one of `ActorResolverInterface`. A question of the log has no effect: where the framework owns the session, it is asked only when the session is already open and its login is valid, or when the access gate has accepted the person; a resolver that fails, or that writes to the log itself, costs only the two fields. A host whose resolver throws while a person acts as another one has none of the two in those lines, so it answers with the two ids.

The library calls the bound `ErrorReporterInterface` (amendment of 2026-12-28): one time for each request answered with 500 or more, in `kernel.terminate`, for each command that ends with an error, and for each queued work that is not tried again. `Observability\ErrorReports` hides what looks like a secret first, and sends `code`, `requestId`, `version` and `environment`, and no id of a person, because the tool is often of another company. What the tool adds by itself, such as the address and the headers of the request, is filtered in the configuration of the tool. A reporter that throws costs one line of the log. A host calls `warnWithoutDestination()` at its start, which says when the tool is bound and nothing gets to it. A fatal error of PHP, such as the end of the memory, is not reported by the library: the tools have a handler of their own for it. Test: `tests/Runtime/StandaloneErrorReportsTest`.

Who keeps a logger does not keep the container (amendment of 2026-12-28). The logger asks for the acting person, and for the pool of the detailed log, by a weak reference (`Kernel\Container\LateService`). A logger that lives longer than its container still writes its lines, without `actorId` and without the detailed log. Test: `tests/Runtime/StandaloneKeptLoggerTest`.

The detailed log (the level `debug`) is turned on for one part, for up to one hour, and turns itself off (`Logging\DebugSwitch`, amendment of 2026-12-28). A part is the module of a channel. `LoggerFactory` with a `DebugSwitch` writes the `debug` lines of a channel only while its part is on; without one, it writes them always, as before. The state is in `cache.app`, because every process of the application reads it, and no new place has to be configured. When the pool cannot be read, or is cleared, every part is off: the log goes on at its normal level, which is the safe side. `middag:log:debug app` is refused where the default logger is not the one of the library, because nothing would change (amendment of 2026-12-29).

An adapter may override any of them (Moodle supplies its actor and origin resolvers). The framework never reads a log path, a channel name or a DSN from a host global.

### The portability gate

`composer check:portability` runs two checks, and `composer check` includes it:

- a deptrac `Host` layer collects every Moodle and WordPress namespace, and no layer may depend on it;
- `bin/portability-scan.php` scans `src/` for host globals, host functions, absolute paths and `require`/`include`.

The floor is zero violations on both, with no allowlist.

### Costs accepted

- A new host capability touches three places: the port, its OSS default and each adapter.
- Adapters trail the framework and may pin different minors of it.
- Some host entry points cannot receive injected services, which forces the bounded static exception in FW-016.
- Neutral defaults mean every consumer configures its own identity.

## Amendment of 2026-12-06

FW-024 retired the experimental tier: every framework port is `@api`. Every host port has its second independent implementation, with a named test in the implementing package. The rule of this record does not change: a host enters only through adapters that implement framework ports.

## Symfony/Laravel reference

Packages and versions (7.4 / 8.1): `symfony/mailer` v7.4.24 / v8.1.12, `symfony/http-foundation` v7.4.25 / v8.1.13, `symfony/translation-contracts` v3.8.1 on both, `symfony/http-client` v7.4.25 / v8.1.13, `symfony/cache` v7.4.25 / v8.1.13. A path with one number is the same line on both.

| Behaviour | Reference (7.4 / 8.1) | Differs |
|---|---|---|
| The mail port a host implements is the transport; the sender is built from it | mailer `Transport/TransportInterface.php:27`, `:32`; `Mailer.php:26`, `:35` | none |
| The translation port is the Contracts interface | translation-contracts `TranslatorInterface.php:19`, `:64`, `:69` | none |
| The cache port is the pool; a host writes the adapter | cache `Adapter/AdapterInterface.php:25`; `Adapter/AbstractAdapter.php:27`, `:39` | none |
| The HTTP client port is the contract; a host writes a decorator | http-client `NoPrivateNetworkHttpClient.php` 7.4 `:34`, 8.1 `:30` (the Symfony decorator as the model) | line shift only |
| The session port is the storage; a host with its own session implements `HostSessionStorage` (FW-021): Moodle extends `PhpBridgeSessionStorage`, where its session is a PHP session, and WordPress writes its own storage | http-foundation `Session/Storage/SessionStorageInterface.php:22`; `PhpBridgeSessionStorage.php:21`, `:33` | none |

No Laravel name is used in this record. The per-port reasoning and the rest of the references are in FW-023 and FW-024.

## Deliberate exceptions

- **The framework keeps its own interfaces for host concepts no Symfony contract covers.** `ConnectionAdapterInterface`, `SqlDialectInterface`, `FilesystemInterface`, `ConfigResolverInterface`, `MaintenanceGateInterface`, `HookfileLoaderInterface`, `HostComponentContextInterface` and `BootstrapInterface` have no Symfony equivalent. Inventing one would not help a host.
- **`HostContext` is a process-wide slot.** It is kept for the standalone runtime, where one component runs per process. FW-016 bounds it, and the per-plugin injection above keeps it out of every host process; a static host entry point takes the context from its plugin's kernel.
- **`_middag_` keys, the `middag.` container namespace, `middag_profiling` and `MIDDAG_ENV` are allowed names.** The framework's internal keys need a reserved prefix that cannot clash with a host key, and its container ids need a namespace that cannot clash with a plugin's services. The names identify the framework, not a plugin, and the guard test holds the list closed.
- **The problem type prefix `urn:middag:error:` and the `middag:*` console command namespace are allowed names:** framework protocol, not component identity. A client matches the problem type, and a scheduler calls the command by name; both name the framework that defines them.
- **Class B ports and the class E loader `ServiceLoaderInterface` have no OSS default.** Host-side ports that cannot work without the host (transaction manager, component name resolver, facade loader) are left unbound, and the framework does not call them unless a consumer binds them. The ports that the composition or the host binds in class A (authenticator, CSRF token verifier, host session storage) are on the same closed list, which matches the matrix in FW-024.
- **Adapters stay in other repositories.** An `Adapter/` directory in the framework would dissolve the boundary, even for a standalone one. The standalone runtime is host-free and lives in `Runtime/`.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| No adapter directory in `src/` | `tests/Architecture/NoHostAdapterDirectoryTest` (`thereIsNoAdapterDirectoryInSrc`) | coded |
| No source file names a host namespace | `tests/Architecture/NoHostAdapterDirectoryTest` (`noSourceFileReferencesAHostNamespace`) | coded |
| No host layer dependency, no host global or function | deptrac `Host` layer and `bin/portability-scan.php`, both in `composer check:portability` | coded |
| The framework runs standalone: a command goes through the bus with no adapter | `tests/Kernel/PrivateByDefaultTest` (`aHandlerWithoutInjectionIsStillFoundByTheBus`) | coded |
| The standalone composition resolves the OSS default of every class A and class C port that is not on the closed list and follows no option, with no adapter bound | `tests/Runtime/StandaloneCompositionTest` (`portDefaults`) | coded |
| Every class C port has a default binding, and every other port has one or is on the closed list of ports bound by the composition or the host (authenticator and capability checker, CSRF token verifier, bootstrap, component context, class B ports with `HostSessionStorage`, `ServiceLoaderInterface`) | `tests/Architecture/PortDefaultsTest` | coded |
| Each logging and observability port resolves to its OSS default, and an adapter's binding replaces it | `tests/Logging/LoggingPortsDefaultsTest` | coded |
| Identity reaches libraries only through `HostComponentContextInterface`: no library class reads `HostContext` | `tests/Architecture/NoHostContextReadTest` | coded |
| Each port a host implements is proven by the conformance kit | the kit classes and `tests/Conformance/KitCoverageTest` of FW-024 | coded |
| Bootstrap contract an adapter implements | `tests/Conformance/BootstrapDefaultsTest` | coded |
| A string literal of `src/` names the framework only through the closed list; the open items below are listed by file and fail the test when they change | `tests/Architecture/NoComponentIdentityDefaultTest` | coded |
| The component id is the host component name, then the application id, normalized to `[a-z0-9_]`; two components in one process get their own default CSRF token id and cache pool namespace in one cache directory; a container without a component falls back to `middag` and reports it once, from the CSRF reader or the default cache pool, whichever is built first | `tests/Kernel/ComponentStateTest` | coded |
| The standalone application id comes from the `composer.json` name, names the session cookie unless one is given, prefixes the cache pools and is the default CSRF token id; a project without a name is refused | `tests/Runtime/StandaloneIdentityTest` | coded |

**Open.** The scan of the string literals of `src/` still finds framework-named literals outside the closed list. The decision of 2026-12-06 kept the error type prefix `urn:middag:error:` and the console command prefix `middag:` on the closed list and settled the component state below; the rest stay as they are until a later decision:

- **Component state, settled.** The defaults that two components must not share derive from the component's id (`Middag\Framework\Kernel\ComponentIdentity`): the host component name from `HostComponentContextInterface`, or in the standalone composition the application id from the `name` of the project's `composer.json` (`create()` refuses a project without one), normalized to lower case with every character outside `[a-z0-9_]` replaced by `_`. The standalone session cookie is `<id>_session` unless `SessionCookieOptions::$name` is given; the default CSRF token id is the id (FW-021); the default cache pool's namespace and fallback directory carry it (FW-023). `middag` remains only as the value of last resort of a container that knows no component. The first such default a process builds, a CSRF id or the default cache pool, logs one warning through PHP's error log that names both defaults; a reader or a pool built by hand with no logger warns nothing. The `XSRF-TOKEN` cookie keeps its name by default, because it is the name the axios and Angular clients read. A name derived from the id would break every such client, so the name is an option instead: two standalone applications on one origin and one cookie path would overwrite each other's cookie, and each then sets `SessionCookieOptions::$xsrfCookieName` and gives its client the same name (axios `xsrfCookieName`). The header the client echoes stays `X-XSRF-TOKEN`. On the hosts the cookie does not collide: WordPress removes it (WP-004), and Moodle writes the sesskey, which every plugin of a session shares.
- **Framework wire and internal defaults, not decided on 2026-12-06.** The console application name `middag`, the dumped container class `MiddagContainer`, the package prefix `middag-io/` of the version guard, the framework namespace prefix of the reserved listener priority pass, the rate limiter id `middag_http_`, the target path session key `_middag.target_path` and the conformance kit table `middag_kit_items`. They keep their current values; renaming each or adding it to the closed list waits on a later decision of this ADR.

## Consumer impact

- **middag-io/moodle:**
  - implements the class A ports it has a host answer for, and the host ports of class B, through the Symfony contracts where the table above names one (mail transport, translator, cache adapter, HTTP decorator, session storage);
  - injects plugin identity through `HostComponentContextInterface`, one per plugin, and never reads `HostContext`; a `lib.php` callback takes it from its plugin's kernel;
  - sets no plugin name in any default;
  - behaviour change: a route without a CSRF token id checks the plugin's component name as its id; with the sesskey, which ignores the id, nothing else changes.
- **middag-io/wordpress:**
  - the same, with one `HostComponentContextInterface` per plugin, never the process-wide slot;
  - its adapter defaults carry no plugin prefix;
  - behaviour change: a route without a CSRF token id checks a nonce whose action is the plugin's own id, no longer `middag`, so a nonce issued before the upgrade for the old action stops validating once.
- **Demo:**
  - `domain/` depends on ports and Symfony contracts only;
  - each target binds its own adapter, and the standalone target binds none;
  - behaviour change: the standalone session cookie is `<application id>_session` instead of `MIDDAGSESSID`, so the sessions open at the upgrade are lost once, and a token issued for the old default CSRF id `middag` stops validating.
- **Boilerplates:**
  - bind identity from the plugin's own constants in the composition root;
  - a default that names the plugin is the plugin's to set, in its own code.
