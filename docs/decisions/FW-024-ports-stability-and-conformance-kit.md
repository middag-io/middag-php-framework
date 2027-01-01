---
title: 'Ports, stability levels and the conformance kit'
status: accepted
date: 2026-12-04
last-updated: 2026-12-31
lang: en
domains: [framework, adapters, portability, stability]
deciders: [leadership]
decision: 'Ports fall in five classes, each with a stability promise; two levels (@api, @internal) since the amendment of 2026-12-06, which retired the experimental tier; one abstract test per host piece in an autoloadable Conformance namespace; adapter routers share one tested common surface.'
related: [FW-001, FW-008, FW-015, FW-016, FW-017, FW-018, FW-020, FW-021, FW-022, FW-023, FW-025, middag-php-moodle:MDL-001, middag-php-wordpress:WP-002, middag-php-wordpress:WP-003]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/bridge-contracts.md]
---

# FW-024: Ports, stability levels and the conformance kit

## Context

FW-015 says a host enters only through adapters that implement framework ports. Four things stay unwritten until this record:

- **Which ports promise what.** Every contract is `@api` in the same way. The contracts differ a lot. Some have three implementations (the standalone default, Moodle, WordPress). Some have one. Some have none in the framework. A promise of "never breaks in a MINOR" is true for the first kind and a guess for the last.
- **A third stability level.** `@api` and `@internal` leave no place for a type that is public and documented but whose shape depends on a second implementation that does not exist yet.
- **A contract an adapter can run.** An adapter author cannot tell whether a transport, a cache adapter or a session storage is right. The only test is the plugin in production. The failures that matter are quiet ones: a cache adapter that never persists, a mail transport that drops a recipient, an HTTP decorator that checks an address and then connects to another.
- **The router.** Moodle and WordPress each have a `RouterInterface` with the same name and the same job. The framework has none. Their `register()` and `generateUrl()` have to agree, and nothing makes them.

The kit has to be reachable from an adapter's own test suite. A test class under `tests/` is not (`autoload-dev` does not ship), so the kit lives in `src/`.

## Decision

### Stability levels

Every type under `src/` carries exactly one of three class-level annotations:

| Annotation | Promise |
|---|---|
| `@api` | Public and supported. Changes follow the rules in `API-STABILITY.md`: additive in a MINOR, breaking only in a MAJOR after deprecation. |
| `@internal` | Implementation detail. May change in any release. |

- A type with no annotation is `@internal`.
- A type never carries two annotations.
- An adapter labels its own ports by the same rule, in its own `API-STABILITY.md`.

### Port classes

A **port** is a contract the framework calls, or whose result a host hands to the framework, and a host implements. Where a Symfony contract does the job, the port is that contract. The adapter promise then falls on the transport, the translator, the cache adapter, the HTTP decorator and the session storage, which are the parts a host actually writes.

| Class | Rule | Promise | Members |
|---|---|---|---|
| A | Common ports. The standalone default and both adapters implement the same contract. | `@api`, full promise. A conformance test is required. | `BootstrapInterface`, `HostComponentContextInterface`, `ConfigResolverInterface`, `MaintenanceGateInterface`, `HookfileLoaderInterface`, `ConnectionAdapterInterface` with `SqlDialectInterface`, `VersionTrackerInterface`, `FilesystemInterface`, `UserContextResolverInterface`, `RecurringTurnInterface`, `AuthenticatorInterface` with `CapabilityCheckerInterface`, `CsrfTokenVerifierInterface`, `ResponseEmitterInterface`, Symfony `TransportInterface` (mail), Symfony `TranslatorInterface` with `TranslationProbeInterface`, Symfony cache `AdapterInterface`, Symfony `HttpClientInterface` as a guarded decorator |
| B, two ends | Host-side ports with no standalone default by nature, implemented by at least two independent parties (an adapter and either the OSS code or the other adapter). | `@api`, full promise, label "host port". | `HostEventBridgeInterface`, `ConditionCompilerInterface`, `SchemaBuilderAdapterInterface`, `HostKernelInterface`, `FacadeLoaderInterface` (since the amendment of 2026-12-06), `HostSessionStorage` (FW-021: the port is the storage, `HostSession` is the state object it reads; Moodle and WordPress each write one, and the standalone uses Symfony's native storage), `TransactionManagerInterface` and `ComponentNameResolverInterface` (since this framework's 2.0.0-rc.15, once the WordPress adapter shipped `WpTransactionManager` and `WpComponentNameResolver`) |
| C | Services the standalone provides. The host already solves the matter. A host may override, and does not have to. | `@api`, full promise. The documentation says what the host offers instead. | Symfony `PasswordHasherInterface`, `SignatureVerifierInterface`, `ErrorReporterInterface`, `ProfileCollectorInterface`, `ActorResolverInterface`, `OriginResolverInterface`, `SecretRedactorInterface`, the Messenger transports and `Middag\Framework\Bus\Schedule\RecurringCommandCatalog` (the read API of the recurring commands, public through `middag.host_entry`, FW-008) |
| D | Concepts both adapters have and the framework has no port for. | `@api` of the adapter that owns it, label "host-specific". The framework does not promise portability. | The router, the host's own authentication objects behind the authenticator port, capability registries and definitions, host CSRF attributes (sesskey, nonce), settings screens, privacy providers, the host's Inertia bootstrap |
| E | Asymmetric between hosts: the adapters shape the contract differently, or the framework has one implementation and no second compatible user. | `@api`; the contract states only what every host shares (amendment of 2026-12-06; was `@experimental`). | `ModuleLoaderInterface`, `ServiceLoaderInterface`, `DeclaresCapabilitiesInterface` (amendment of 2026-12-28: the optional part of the capability checker, FW-020) |

Rules that follow from the table:

- A class A or two-ended class B port needs two independent implementations before it is `@api`. A null stub is not one.
- There is no `@experimental` list: `ExperimentalListTest` fails on any `@experimental` tag in `src/` (amendment of 2026-12-06).
- A one-ended class B port's second independent implementation, with its kit test or (for a port with no kit piece) a named test in the implementing package, must exist before 2.0.0 (amendment of 2026-12-06; it no longer has to ship in the same release as an `@api` mark). The matrix in `API-STABILITY.md` ("Ports") is the one place that says which class a contract is in, and a test keeps it complete.
- A class D concept becomes a port only through a new record. An adapter does not move it by itself.
- The adapter's own `@api` wrappers around a host API are extension points only where the adapter names them as such, and they carry the full `@api` promise (amendment of 2026-12-22; they were a second tier). When the host changes that API, a MINOR adds the new form and marks the old one `@deprecated`, naming the replacement; the old form stays until a MAJOR. The public page says the rule and where an exception is announced: [When a host breaks](https://docs.middag.dev/libraries/reference/versioning-and-compatibility#when-a-host-breaks). One rare exception: when the host itself breaks and there is no way to keep the old form, the break may ship outside a MAJOR, always announced in the official documentation with what to change in the code. `API-STABILITY.md` states the same rule.

### The conformance kit

**Placement.** Each kit class lives in a `Conformance` sub-namespace of the concern it tests, inside `src/`, so the existing `autoload` PSR-4 root covers it: `src/<Concern>/Conformance/<Piece>ConformanceTestCase.php`, namespace `Middag\Framework\<Concern>\Conformance`. Nothing is added to `autoload-dev`. Every kit class is `@api` and listed in `API-STABILITY.md`.

**Rules for every kit class.**

- It is `abstract`, extends `PHPUnit\Framework\TestCase`, and the clauses are `final public` methods marked `#[Test]`. A subclass cannot weaken a clause.
- The host supplies only `abstract protected function create...()` factories and a few `protected function supports...(): bool` capability methods that the class docblock lists. A capability method picks between two assertions. It never skips a clause.
- A clause uses a unique random key, id or path per run. It never relies on an empty host store, and it never needs a global to be clean.
- PHPUnit is a `require-dev` and gets a `suggest` entry (`phpunit/phpunit ^11.0`). The class loads only when a host test extends it, so a production install needs no PHPUnit.
- Host-specific fixtures (a database reset, a Moodle `resetAfterTest()`) go in the subclass `setUp()` or in its factory.
- A MINOR adds new kit classes. It never adds a clause or an abstract factory to an existing kit class, because that fails an adapter that did nothing wrong. A new clause on an existing class ships in a MAJOR. A PATCH may fix a clause that asserted the wrong thing.
- Deptrac gets a `Conformance` layer (every namespace segment named `Conformance`) that may depend on the framework, Symfony, PSR and PHPUnit. No other layer may depend on it.
- For each kit class the framework has one test in `tests/Conformance/` that extends it and returns the OSS default, or a fixture implementation where no default exists (`tests/Conformance/Fixture/`). The suite runs in the normal test run on both Symfony lines. A second test, `KitDetectsViolationsTest`, runs each kit class against a deliberately wrong fixture and expects it to fail, so a kit that passes everything is caught.

**Pieces.**

| Piece | Kit class (`Middag\Framework\...`) | The host supplies | Clauses, in short |
|---|---|---|---|
| Session storage | `Http\Session\Conformance\HostSessionStorageConformanceTestCase` | `createStorage(): HostSessionStorage` (a new storage whose host session is open), `closeHostSession(HostSessionStorage $storage): void`, `persistedAttribute(HostSessionStorage $storage, string $name): mixed`; `supportsRegenerate()` and `supportsSave()` are answers of the storage itself, not hooks | An open host session starts and keeps attributes; `start()`, `getBag()` and a write through `HostSession` throw `HostSessionInactiveException` while the host session is closed; a write while it is open reaches the host store. With `supportsRegenerate()` false, `regenerate()`, and `HostSession::invalidate()` and `migrate()`, throw `HostSessionOwnedException` before any change; with it true they change the id and keep the data. With `supportsSave()` false, `save()` does nothing; with it true, `save()` persists the bags. The answers equal those of the storage. |
| CSRF token verifier | `Http\Security\Conformance\CsrfTokenVerifierConformanceTestCase` | `verifier(): CsrfTokenVerifierInterface` (the same instance and session on every call), `sign(Request $request, string $tokenId): void` (puts a valid token on the request the way the host's client sends it); overridable: `honoursTokenId(): bool` (default `true`), `request(string $method): Request` (default a same-origin request with no token), `signWith(Request $request, string $token): void` (default: the `X-CSRF-Token` header); and abstract: `anotherSessionVerifier(): CsrfTokenVerifierInterface` (a verifier bound to another session); for a verifier with a stateless hook (it overrides `statelessRequestIsValid()`): `statelessRequest(): ?Request` (a same-origin request the hook accepts with no token and no cookie session), `statelessRequestOfAnotherUser(): ?Request` (a valid stateless credential of another user) and `withCookieSession(Request $request): void` (the host's real session cookie, with the host session booted from it, never a flag); `hostSessionIsPerEntry(): bool` (default `false`) and `hostSessionStorage(): ?HostSessionStorage` for a host whose stateless entry never reads the session cookie | `getToken()` returns a non-empty string; a safe method (`GET`, `HEAD`, `OPTIONS`) is valid with no token; a token from `getToken()` validates for the same request; a token with one changed byte, an empty one and a token of another session do not; with `honoursTokenId()` true, a token of another id does not. `isRequestValid()` answers `true` for a safe method with no token, `false` for an unsafe method with no token, `false` when the origin differs even with a valid token, and `false` for a POST that carries a method override to a safe method. A verifier with a stateless hook must supply both stateless requests; a request the hook accepts never acts as the cookie's user: with the cookie session on it, a cross-origin request is refused and another user's credential is refused, or, for a per-entry host, the cookie opens no host session on the stateless entry and leaves the verdict unchanged. An ambient credential (`REMOTE_USER`, `PHP_AUTH_USER`) keeps a cross-origin request refused. |
| Authenticator and capability checker | `Http\Security\Conformance\AccessConformanceTestCase` | the factories named in FW-020 | The access decision order and fail-closed cases of FW-020, and the end of every session of a person (amendment of 2026-12-28). |
| Access order | `Http\Security\Conformance\AccessInvariantConformanceTestCase` | the factories named in FW-020; overridable `createKernel(AccessGate $gate, callable $middleware, ValueResolverInterface $resolver): HttpKernelInterface`, the kernel the adapter composes (it decides access with the fixture's ports, registers `$middleware` on `kernel.controller` at priority 64 and offers `$resolver`); the default is a Symfony `HttpKernel` with `RouteAccessListener` over `$gate` at priority 128 | No middleware, argument resolver or action runs before login, capability and CSRF are decided, in that order, through the kernel the hook returns. |
| Unknown capability | `Http\Security\Conformance\UnknownCapabilityDeniesConformanceTestCase` | the factories of the access kit (FW-020) | A capability the host does not know, a checker that throws and a requirement whose scope comes from two sources each give `AccessOutcome::CapabilityDenied` (403), never a grant and never a 500. |
| Mail transport | `Mail\Conformance\MailTransportConformanceTestCase` | `createTransport(): TransportInterface`, `delivered(): list<object>`, `acceptedRecipients(): list<string>` | An `Email` to an accepted recipient is delivered once; a `RawMessage` that is not an `Email` and an envelope recipient outside `acceptedRecipients()` throw `TransportException` and deliver nothing, not even in part; `(string) $transport` is not empty and has no credential. |
| HTTP decorator | `Http\Client\Conformance\HttpClientDecoratorConformanceTestCase` | `createDecoratedClient(HttpClientInterface $inner, \Closure $resolve): HttpClientInterface`, where `$resolve(string $host): string` is the host's DNS seam; optional `createProxiedClient(HttpClientInterface $inner, \Closure $resolve, string $proxyIp): ?HttpClientInterface` for a host with a proxy (the proxy case is skipped when it returns null) | A loopback, private, link-local and metadata address (literal or by name) throws `TransportExceptionInterface` and the inner client is never called; the address that was checked is passed as `$options['resolve'][$host]` on the first request and on every redirect hop; a second DNS answer that is private is never used; a redirect to a private host throws; `Authorization` and `Cookie` do not follow a redirect to another origin. |
| Cache adapter | `Cache\Conformance\CacheAdapterConformanceTestCase` | `createAdapter(): AdapterInterface` (a new instance over the same backend on each call), `persistsAcrossInstances(): bool`, `createMisconfigured(): ?\Closure`; overridable `breakBackend(): ?\Closure` (default `null`), `refuseToClear(string $key): ?\Closure` (default `null`: the kit refuses the entry in front of the adapter; amendment of 2026-12-31) and `createPool()` (default: the guard of `CacheBindings`) (amendment of 2026-12-28) | A value saved through one instance is read through another (unless the host says it is per request, and says so in its documentation); TTL is honoured per item; `clear()` after `enableVersioning()` hides old keys; the Contracts `get()` callback runs once; a misconfigured adapter throws at construction and never falls back to memory; a backend that failed is not asked for a while, and what was cleared meanwhile does not come back (skipped where the suite cannot take its backend down); an entry that the backend refuses to clear stops no other, is tried again, and never takes a new value out; inside a transaction the pool is neither read nor written, and an entry is cleared after the commit. |
| Translator | `Translation\Conformance\TranslatorConformanceTestCase` | `createTranslator(): TranslatorInterface`, `knownId(): array{id: string, domain: ?string, text: string}`; overridable `createProbe(TranslatorInterface $translator): TranslationProbeInterface` (for a host whose translator does not implement the probe) and `otherLocale(): ?array` | `trans()` honours `$locale` when given; an unknown id comes back as the formatted id; `%count%` plurals and placeholders work; `getLocale()` is not empty; `has()` (from `TranslationProbeInterface`) is true for the known id, also when its text equals the id, and false for an id the catalogue does not hold (a host lookup that echoes the id for a missing string, such as Moodle's `[[key]]`, counts as missing), as FW-023 decides. |
| Response emitter | `Http\Conformance\ResponseEmitterConformanceTestCase` | `hostBootstrapFile(): string`, `emitterExpression(): string` | The rules of FW-001, run in a child `php -S` process as `tests/Http/Session/NativeSessionWebSapiTest` does: first value of a header replaces, later values append, `Set-Cookie` always appends, the body goes through `sendContent()` and a `StreamedResponse` streams, nothing calls `fastcgi_finish_request()` or `flush()`, and with headers already sent the body still goes out. |
| Connection and dialect | `Database\Conformance\ConnectionDialectConformanceTestCase` | `createConnection(): ConnectionAdapterInterface` | `execute()`, `fetch()` and `fetchAll()` with bound parameters; a repeated key raises `MiddagDuplicateRecordException` with no text of the database, and a missing required value does not (amendment of 2026-12-28); `transaction()` commits and rolls back on a `Throwable` and rethrows it; `supports()` answers `false` for a case it does not know; the dialect quotes `table()`, builds `inClause()`, `limitOffset()` and `upsertClause()` that run against the connection. |
| Config | `Kernel\Conformance\ConfigResolverConformanceTestCase` | `createResolver(): ConfigResolverInterface`, `seed(string $key, ?string $entitySlug, string $value): void`, `createResolverWithTwoSources(string $key, string $winner, string $loser): ?ConfigResolverInterface` and `createResolverWithAFixedGeneralValue(string $key, string $entitySlug, string $general, string $own): ?ConfigResolverInterface` (null for a host with a single source) | A missing key gives the default; `has()` is false for a missing or empty value; a seeded value comes back as a string; an entity-scoped value does not answer for the global key; a blank value goes back to the default, unless the caller accepts a blank; the origin names the source, never the value; the origin of an entity is the one of its own value, and the origin names the sources that lost (amendment of 2026-12-28); the value of an entity wins over a general one of any source, and a blank one of the entity goes back to the general (2026-12-31). |
| Filesystem | `Filesystem\Conformance\FilesystemConformanceTestCase` | `createFilesystem(): FilesystemInterface`; overridable `refusesATakenPathInOneStep(): bool` (default `true`), `createFilesystemThatAcceptsTheRisks(): FilesystemInterface` (default: the same filesystem) `closeTheFolderOf(string $path): ?Closure` (default `null`), `keepsTheOpenedVersion(): bool` and `readsAnOpenFileAgain(): bool` (both default `true`) | Write then read gives the same bytes, with intermediate directories; `read()` of a missing file throws `MiddagInfrastructureException`; `delete()` of a missing file does not throw; a path with `..` or a NUL byte throws and nothing outside the root is touched. A taken path is refused with `MiddagConflictException` unless the call asks to replace, also with every risk accepted; a store with no single step for that refuses with `store_not_in_one_step`; a folder that accepts no new file is refused with `store_not_whole` until the risk is accepted. Contents whose SHA-256 is not the one that the call gave are refused with `digest_mismatch` before anything is written, and a text that is not a SHA-256 is an error of the caller (amendment of 2026-12-29). `open()` of a missing file throws at the call; the pieces have at most 1 MiB, are of the version that was opened, and each reading keeps its own range; a closed file refuses to read and closes again (amendment of 2026-12-28). The kit runs in one process, so it cannot see an implementation that checks the path and then renames: each one proves it with a test of its own, with many processes. |
| Transaction manager | `Database\Conformance\TransactionManagerConformanceTestCase` | `createManager(): TransactionManagerInterface`, `save(string $name): void`, `saved(): list<string>`, `loggedFailures(): int`, `inATransactionOfTheConnection(callable $operation): void`, `openATransactionOutside(): ?Closure` (null where the host does not let the library see one) | A work asked for after the commit runs after the outermost commit, in the order of registration, and now when there is no transaction; what was undone never runs; a work asked by a work goes to the end; one that fails stops no other and undoes nothing, and is told to the log and never thrown, also with no transaction (amendment of 2026-12-28); the manager and `transaction()` of the connection keep one list; in a transaction opened outside the library the work does not run. |
| Version tracker | `Database\Conformance\VersionTrackerConformanceTestCase` | `createTracker(): VersionTrackerInterface` | `getVersion()` is 0 before the first `setVersion()`; a stored version is read back by a new tracker instance; a lower version can be stored. |
| Indexes of a schema | `Database\Conformance\SchemaIndexConformanceTestCase` | `createAdapter(): SchemaBuilderAdapterInterface` | An index is dropped and the others stay; to drop one that does not exist is not an error; to drop one without its columns is refused, and so is the name of one with the columns of another, except where the host gives its own names (`hostNamesTheIndexes()`) (2026-12-31). |
| User context | `Bus\Conformance\UserContextResolverConformanceTestCase` | `createResolver(): UserContextResolverInterface`, `actAsAnonymous(): void`, `actAsUser(int\|string $id): void`, `actAsSystemWork(): void`, `supportsImpersonation(): bool`; overridable `supportsStringIds(): bool` (default `true`) and `actAsAnother(int\|string $actorId, int\|string $userId): array` | `null` for anonymous; the id that was set, with its type, for a user; `null` for work no user asked for (a CLI command, a cron or scheduler run), even with a user authenticated in the process. A user who acts for themselves has one name; with `supportsImpersonation()` true, `actAsAnother()` gives the two names and the limit, and the end of the entry or system work gives none; each host answers whether it has such an entry (amendment of 2026-12-28). |
| Turn of a recurring command | `Bus\Conformance\RecurringTurnConformanceTestCase` | `createTurn(): RecurringTurnInterface`, `whileAnotherProcessRuns(RecurringCommandDeclaration $declaration, callable $meanwhile): void` (a second holder of the real lock, such as another connection) | The work runs and the turn comes back; over another run the answer is `false` and the work does not run; another declaration of the same command has its own turn; a run that fails gives the turn back and its failure reaches the caller. |
| Turn of a queued run (amendment of 2026-12-30) | `Bus\Conformance\RecurringTurnStoreConformanceTestCase` | `createStore(): RecurringTurnStoreInterface` (each call stands for another process over the same place) | What is kept is read by another process; `swap()` changes only what it was told that is there; what was taken out is gone |
| Maintenance gate | `Kernel\Conformance\MaintenanceGateConformanceTestCase` | `createGate(): MaintenanceGateInterface`, `enterMaintenance(): void`, `leaveMaintenance(): void` | False in normal state, true after `enterMaintenance()`, false after `leaveMaintenance()`; the call does not throw. |
| Hookfile loader | `Kernel\Conformance\HookfileLoaderConformanceTestCase` | `createLoader(string $directory): HookfileLoaderInterface` | `discover()` lists absolute paths of the hookfiles in the directory and nothing else; `load()` returns true for a good file; for a file that throws it returns false, does not rethrow, and the next `load()` of a good file still works. |
| Host component context | `Kernel\Conformance\HostComponentContextConformanceTestCase` | `createContext(): HostComponentContextInterface` | `componentName()` and `assetVersion()` are not empty; `basePath()` is null or an existing absolute directory; two instances built the same way answer the same. |
| Bootstrap | `Kernel\Conformance\BootstrapConformanceTestCase` | `createBootstrap(): BootstrapInterface` | `platform()` is a non-empty lowercase identifier; `getProjectRoot()` is empty or an existing directory; `configure()` on a fresh `ContainerBuilder` throws nothing and leaves a container that compiles with the framework passes. |
| Failed-module registry | `Kernel\Conformance\FailedModuleRegistryConformanceTestCase` | `createRegistry(): FailedModuleRegistryInterface` (an empty registry of a fresh boot cycle) | A fresh registry is empty; `has()` reports a registered slug and no other; `all()` keys every failure by slug, in order, with the exception, the distribution as given, the exception's message and a Unix timestamp in seconds. |
| Loader failure policy | `Kernel\Conformance\LoaderFailurePolicyConformanceTestCase` | `createPolicy(): LoaderFailurePolicyInterface` (a policy of a fresh boot cycle), `classOfAnIsolatedModule(): string`, `otherClassOfTheIsolatedModule(): string`, `classOfAnotherModule(): string`, `classOfAPropagatedFailure(): ?string` (null when the host isolates every failure) | No class is skipped before a failure; a failure the policy isolates returns `true` and then skips the class that failed and the other classes of the same module, never those of another module; the same module met again, in another artifact, is isolated once more and spreads to no other module; a failure it does not isolate propagates, by returning `false` or by throwing. |
| Service loader | `Kernel\Conformance\ServiceLoaderConformanceTestCase` | `createLoader(ContainerBuilder $container): ServiceLoaderInterface`, `serviceClass(): string` (discovered, its only constructor argument is the next one), `dependencyClass(): string` (discovered, constructible with no arguments), `classOutsideTheLoader(): string` | Nothing is registered at construction; `load()` registers the discovered classes under their own name in the container the loader was given, with autowiring metadata and no argument wired by hand, and Symfony's autowire pass resolves that constructor to the other discovered class; a class outside the resource is not registered; `load()` does not compile, so a definition the host registers for the same id afterwards replaces the discovered one and the container still compiles. |
| Host receiver | `Bus\Conformance\HostReceiverConformanceTestCase` | the hooks listed in FW-008 "Host contract" (`createReceiver(): TransportInterface`, `enqueue()`, `pendingCount()`, `insertUndecodableRow()`, `loggedMessages()`) | A host receiver drains the queue and exits, retries, uses the failure transport and rejects a poison row, as FW-008 defines it. |
| Durable failure transport | `Bus\Conformance\DurableFailureTransportConformanceTestCase` | `createFactory()` and `dsn()` (the factory and a DSN of its durable scheme), `createFailureTransport()` and `reopenFailureTransport()` (`TransportInterface&ListableReceiverInterface&MessageCountAwareInterface`, the second a new transport over the store of the first); optional `failedEnvelope(string $value): Envelope`, `valueOf(Envelope $envelope): string` and `unknownId()` for a transport that keeps only messages it can resolve | A sent failure is listed and counted with a `TransportMessageIdStamp`; a new transport over the same store still lists it; `find()` returns it by the listed id and null for an id never given; `reject()` and `ack()` forget it; a retry that fails with retries left (sent again with its delay, then the retried copy acked) keeps it, found by the new id and listed at most once; the factory supports its own scheme and builds a transport of the contract. The transports of every `DurableFailureTransportFactoryInterface` pass it. |
| Host task failure | `Bus\Conformance\HostTaskFailureSemanticsConformanceTestCase` | the hooks listed in FW-008 "Host contract" (`runTask()`, `runTaskWithFailingBoot()`, `hostQueue()`, `failureTransport()`, `retryStrategy()`, `failQueueWrites()`, `originalWasSettled()`, `criticalLog()`) | The retry and failure-transport behaviour of a host-run task, as FW-008 defines it. |
| Entity source (amendment of 2026-12-28) | `Form\Conformance\EntitySourceConformanceTestCase` | `createSource(): EntitySourceInterface`, `scope(): array`, and example ids: `allowedValue()`, `valueOfAnotherCustomer()`, `valueOfAnotherScope()`, `missingValue()`, `savedValueNoLongerAllowed()`, `moreThanTwentyAllowedValues(): ?array` (null for a source that never has so many); overridable `searchTerm(): string` (default empty) | `choosable()` answers only what may be chosen in the scope; a value of another customer or of another scope is like a missing one; a saved value that may not be chosen any more comes back marked; an unknown scope key is refused by both methods; the search gives only what may be chosen; the check has no limit of values |
| Place of personal data (amendment of 2026-12-28) | `Privacy\Conformance\PersonalDataPlaceConformanceTestCase` | `createPlace(): PersonalDataPlaceInterface`, the ids `person()`, `anotherPerson()` and `personWithNoData()`, and `store(int\|string $person): int\|string`, which puts one item in the place and returns a value that only it has | The name is a code; the export brings the person and nobody else, in the same order each time, in named fields with plain values or an open file; what is still there after an erasure is said to be kept; erasing again finds nothing and does not fail; erasing one person leaves the others |
| Router surface | `Http\Routing\Conformance\RouterSignatureConformanceTestCase` | `createRouter(): UrlGeneratorInterface` | The common surface below. |

The kit runs against the framework's defaults and fixtures in CI. A host adds one `final` subclass per piece in its own test suite, and a release of the adapter is cut only when they pass.

### Common surface of an adapter router

The framework has no `RouterInterface`, and none is added. Each adapter keeps its own, `@api` of that adapter with the label "host-specific" (class D). One part is the same in both and is fixed here, and a shared test enforces it.

```php
public function register(
    string $name,
    string $path,
    string $controller,   // class name
    string $method,       // action name
    array $requirements = [],
    array $methods = [],  // list<string>; an empty list means any method
): void;

public function generateUrl(
    string $route,
    array $parameters = [],
    int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH,
): string;

public function getRoutes(): RouteCollection;
```

- The router implements `Symfony\Component\Routing\Generator\UrlGeneratorInterface`, which extends `RequestContextAwareInterface`. That gives `generate()`, `getContext(): RequestContext` and `setContext(RequestContext): void`. `getContext()` never returns null: an adapter builds a context at construction.
- `generateUrl()` and `generate()` return the same string for the same input.
- **Methods.** `register()` stores the methods in Symfony's `Route`, which upper-cases them. An empty `$methods` stores an empty list, and the Symfony matcher treats an empty list as any method. An adapter does not translate an empty list to GET.
- **Generation never returns an empty string.** An unknown route throws `Symfony\Component\Routing\Exception\RouteNotFoundException`. A missing mandatory parameter throws `MissingMandatoryParametersException`. A parameter that fails its requirement throws `InvalidParameterException`. An adapter may not catch them and return `''` or a fallback URL.
- **Context.** After `setContext()`, `getContext()` returns the same object, and an absolute URL uses its scheme, host and base path.
- **Test.** `RouterSignatureConformanceTestCase` has one abstract factory, `createRouter(): UrlGeneratorInterface`, returning a router with no route. Its clauses:
  - `ReflectionMethod` checks of `register()`, `generateUrl()` and `getRoutes()`: parameter names, order, types, defaults and return types equal the block above;
  - the router is an `instanceof` of `UrlGeneratorInterface` and of `RequestContextAwareInterface`;
  - a route registered with no methods answers `GET`, `POST` and `DELETE` through `UrlMatcher` over `getRoutes()`;
  - a route registered with `['post']` stores `['POST']` and answers only `POST`;
  - `generateUrl()` fills a path parameter, puts an extra parameter in the query string, and honours `ABSOLUTE_URL`;
  - the three exceptions above, and never `''`.
- Moodle and WordPress each extend it with their router. A router that cannot return `UrlGeneratorInterface` fails the factory's return type, which is the intended failure.

### Where the lists live

- `API-STABILITY.md` has the section "Ports" (the matrix of classes A to E, with each contract, its class, its promise and the default the standalone binds).
- `ApiStabilityListTest` checks the `@api` list. `ExperimentalListTest` checks that no `@experimental` tag remains (amendment of 2026-12-06; it checked the closed list before). `PortMatrixTest` checks that every interface under a `Contract` namespace, and every Symfony contract named in the table above, is in the matrix with a class.

## Symfony/Laravel reference

Versions (7.4 / 8.1): `symfony/routing` v7.4.24 / v8.1.12; `symfony/mailer`, `symfony/mime`, `symfony/messenger`, `symfony/translation` v7.4.24 / v8.1.12; `symfony/http-client`, `symfony/http-foundation`, `symfony/cache` v7.4.25 / v8.1.13; `symfony/security-csrf` v7.4.25 / v8.1.0; `symfony/translation-contracts`, `symfony/http-client-contracts`, `symfony/cache-contracts` v3.8.1 on both; `laravel/framework` v13.45.0 (`Illuminate/`). All paths are inside the package. A path with one number is the same line on 7.4 and 8.1.

| Behaviour | Reference (7.4 / 8.1) | Differs |
|---|---|---|
| The URL generator contract extends the context contract and lists the three exceptions | routing `Generator/UrlGeneratorInterface.php:32`, `:74-79`; `RequestContextAwareInterface.php:14`, `:19`, `:24` | none |
| An unknown route throws `RouteNotFoundException` | routing `Generator/UrlGenerator.php:104`, `:119`; `Exception/RouteNotFoundException.php:19` | none |
| A missing mandatory parameter throws `MissingMandatoryParametersException`; a bad value throws `InvalidParameterException` | routing `Generator/UrlGenerator.php` `doGenerate()` `:144`; missing `7.4:163` / `8.1:162`; invalid 7.4 `:179`, `:193` / 8.1 `:178`, `:192`; `Exception/MissingMandatoryParametersException.php:20`, `:28` | line shifts only |
| `Route` upper-cases methods; an empty list means any method | routing `Route.php:49`, `:178`, `:191-193`; `Matcher/UrlMatcher.php:134`, `:187` | none |
| `RouterInterface` joins matching and generation (the framework takes the generator half only) | routing `RouterInterface.php:24`, `:32` | none |
| Laravel `route()` throws Symfony's `RouteNotFoundException` on an unknown name | `Routing/UrlGenerator.php:539`, `:554` | not Symfony |
| Laravel throws `UrlGenerationException` on a missing parameter | `Routing/RouteUrlGenerator.php:96`; `Routing/Exceptions/UrlGenerationException.php:9`, `:18` | not Symfony |
| Laravel `any()` registers a fixed verb list, not an empty one | `Routing/Router.php:136`, `:242` | not Symfony |
| Mail transport contract; `send(RawMessage, ?Envelope)` | mailer `Transport/TransportInterface.php:27`, `:32` | none |
| `AbstractTransport::send()` builds the envelope, dispatches events, calls `doSend()` | mailer `Transport/AbstractTransport.php:31`, `:61`, `:64`, `:106` | none |
| A bare `RawMessage` without an explicit envelope is refused by `Envelope::create()` with Symfony's `LogicException`, and a subclass is not; the host transport's own refusal of a non-`Email` is a `TransportException` (kit clause) | mailer `Envelope.php:36-41`; mime `RawMessage.php:19`; mime `Email.php:26`, `:181`, `:229` | none |
| `TransportException` for a transport failure; the `null` DSN transport | mailer `Exception/TransportException.php:17`; `Transport/NullTransport.php:21`, `:23`; `Transport/NullTransportFactory.php:23` | none |
| `HttpClientInterface::request()` and the `resolve` option | http-client-contracts `HttpClientInterface.php:24`, `:65-66`, `:113` | none |
| `resolve` is normalized by the client | http-client `HttpClientTrait.php` 7.4 `:224-233`; 8.1 `:225-234` | line shifts only |
| The Symfony guard pins the checked IP through `resolve` | http-client `NoPrivateNetworkHttpClient.php` 7.4 `:34`, `:89`, `:229-261`; 8.1 `:30`, `:84`, `:146-178` | line shifts only |
| The redirect hop is checked and re-pinned | 7.4: `NoPrivateNetworkHttpClient.php:142`, `:160-161` (loop inside the class). 8.1: `$checkHost` `:105-108`, `followRedirects()` call `:124`, `Internal/FollowRedirectsTrait.php:23-25`, `:34`, hop callback `:87` (trait marked `@internal`) | **differs**: the loop is in the class on 7.4 and in an internal trait on 8.1 |
| `NoPrivateNetworkHttpClient` constructor | http-client `NoPrivateNetworkHttpClient.php` 7.4 `:51`; 8.1 `:52` (adds `$allowList`) | **differs**: `$allowList` from 8.1 |
| `Authorization` and `Cookie` are dropped on a redirect to another origin | http-client 7.4 `NoPrivateNetworkHttpClient.php:137`, `:178`, `:188`; 8.1 `Internal/FollowRedirectsTrait.php:53` | **differs**: in the class on 7.4, in the internal trait on 8.1 |
| `TransportException` of the HTTP client; `MockHttpClient` as the test double | http-client `Exception/TransportException.php:19`; `MockHttpClient.php:27` | none |
| Translator contract: `trans()` with locale, `getLocale()` | translation-contracts `TranslatorInterface.php:19`, `:64`, `:69` | none |
| `TranslatorBagInterface` and `MessageCatalogueInterface::has()` | translation `TranslatorBagInterface.php:19`, `:28`; `MessageCatalogueInterface.php:57`; `Translator.php:34`, `getCatalogue()` 7.4 `:228` / 8.1 `:226` | line shifts only |
| Cache pool contract, `clear($prefix)`, `AbstractAdapter`, `enableVersioning()` | cache `Adapter/AdapterInterface.php:25`, `:34`; `Adapter/AbstractAdapter.php:27`, `:39`; `Traits/AbstractAdapterTrait.php:276`; `Psr16Cache.php:28`, `:36`; cache-contracts `CacheInterface.php:22`, `:47` | none |
| Session storage contract and the PHP bridge storage | http-foundation `Session/Storage/SessionStorageInterface.php:22`, `:29`, `:83`, `:96`, `:101`; `PhpBridgeSessionStorage.php:21`, `:33`; `NativeSessionStorage.php` `regenerate()` 7.4 `:192` / 8.1 `:179`; `Session/Session.php:145`, `:152` | line shifts only |
| CSRF manager contract | security-csrf `CsrfTokenManagerInterface.php:19`, `:31-56`; `CsrfTokenManager.php:27`, `:40`, `:95`; `TokenStorage/ClearableTokenStorageInterface.php:17`, `:22` | none |
| Response emission: `send()`, `sendHeaders()`, `sendContent()`, the header replace flag | http-foundation `Response.php` 7.4 `:400`, `:316`, `:386`, `:354`; 8.1 `:405`, `:322`, `:391`, `:359`; `StreamedResponse.php:95`, `:113` | line shifts only |
| A Symfony component is marked `@experimental`, then the mark is lifted in a later release | messenger `CHANGELOG.md` 7.4 `:317`, `:175`; 8.1 `:339`, `:197` | none |

Behaviour that differs between 7.4 and 8.1:

- **Redirect loop of the HTTP guard.** On 7.4 it is inside `NoPrivateNetworkHttpClient::request()`. On 8.1 it is in `Internal\FollowRedirectsTrait`, which is `@internal`. The kit clause on redirects runs on both lines, so a change in either shows in CI. The framework's own decorator (FW-023) uses only public API.
- **`$allowList`.** It exists from 8.1. No kit clause uses it.
- **Everything else** in this record behaves the same on both lines. Only line numbers move.

Every cited line was opened in both trees. Symfony's own history of marking a component `@experimental` and lifting the mark later is the model for the closed list and its exit rule.

## Deliberate exceptions

- **A third stability level that Symfony does not use in code (retired by the amendment of 2026-12-06).** Symfony's backward compatibility promise knows `@internal` and public, and the `@experimental` mark exists only in its history. The framework used it, up to 2.0.0-rc.13, for the types whose shape waited on a second implementation. The amendment returned to Symfony's two levels.
- **The kit ships in `src/`, with PHPUnit as a `suggest`.** A kit under `tests/` is not reachable by an adapter, and a production install never loads the kit classes. A separate `middag-io/framework-testing` package would add a release train for the same code.
- **The kit never skips a clause.** Capability methods choose between two assertions. A test kit with a skip switch lets an adapter pass by opting out.
- **A new kit clause ships in a MAJOR.** Adding a clause to a released kit class is a break for an adapter, as a new method on an `@api` interface is. A MINOR adds new classes only.
- **The emitter clause runs a child web server.** The clauses are about `header()` calls, which PHP ignores under the CLI. The cost is a slower test and a `hostBootstrapFile()` the host must write.
- **The HTTP decorator clause needs a DNS seam.** The only way to prove "the address that was checked is the address used" is to control resolution. A host guard that cannot take a resolver closure cannot be tested, so it adds the seam.
- **Persistence is a clause, with one declared exception.** `persistsAcrossInstances()` returns false only for a host whose cache is per request by nature, and its documentation says so. The default for every shipped adapter is true.
- **The router has no interface in the framework.** Each adapter keeps its own `RouterInterface` (class D). A new framework interface would have one consumer per adapter and no second user. The shared test fixes the one part that matters. The cost is that the framework cannot type-hint a router, and does not need to.
- **`getRoutes()` is in the common surface** only so the test can read the stored `Route`. It is the same in both adapters today.
- **Kit classes carry no `@experimental` mark.** A clause set that can change in a MINOR would defeat its purpose. The kit is `@api`, with the clause rule above. Since the amendment of 2026-12-06 no type carries the mark.
- **`FacadeLoaderInterface` was `@experimental` although a plugin package depended on it (until the amendment of 2026-12-06).** Up to 2.0.0-rc.13 only the Moodle adapter implemented it, and `KernelPasses::register()` takes an `iterable` of facade classes, so one end gave no second user to fix the shape. The WordPress adapter's `WpFacadeLoader` is that second implementation, and the amendment moved the interface to `@api`.
- **`ModuleLoaderInterface` and `ServiceLoaderInterface` were `@experimental` although they existed (until the amendment of 2026-12-06).** `ModuleLoaderInterface` has one OSS implementation, `ModuleLoader` (closed list, FW-025), and the host loaders shape their module rows differently. The amendment settled the row shape as five required keys and an open remainder. `ServiceLoaderInterface` (`Middag\Framework\Kernel\Contract`, extends `LoaderInterface`) is the contract of a host's discovery loader: no production implementation ships, because a host's layout decides what a service is, and since MFM-127 the contract has a conformance kit of its own, run against an open-source reference loader over `Kernel\ServiceDiscovery` (middag-io/middag-php-framework#271). Both are `@api` in class E.

## Amendment of 2026-12-31: what is public, and the result is part of the promise

- **What is public.** A type is `@api` when the code of a plugin or of an application calls it, extends it or receives it. A type that only the library connects is `@internal`. In doubt, it is `@api`. By this rule 13 types became `@internal` before `2.0.0`; `API-STABILITY.md` lists them.
- **A class that only the kernel builds.** A listener or a value resolver stays `@api` when an application uses its name, its constants, its event or its priority, and its constructor is `@internal`. A new dependency of the framework then does not wait for a MAJOR.
- **The result is part of the promise.** An improvement that changes it arrives turned off, in a MINOR, and becomes the default only in a MAJOR. The correction of a defect or of a security failure holds at once.
- **Enforcement.** `ApiStabilityListTest`, `KernelBuiltConstructorsTest` and `EnumEvolutionListTest`, under `tests/Tooling`.

## Amendment of 2026-12-28: the transaction manager is a class A port

`TransactionManagerInterface` gains `afterCommit()`, and the standalone composition binds a manager over its own connection. The port moves from class B to class A, with a conformance kit. The composition binds it only together with its own connection adapter: an application that brings another connection brings its manager too, because one list serves both. Whether an inner failure dooms the outer transaction stays host-defined; in the standalone manager the inner part is a savepoint. (Replaced on the same day, by the amendment below.)

## Amendment of 2026-12-28: the first failure ends the whole transaction

**Decision.** On every host, the first failure of any boundary ends the whole transaction, also when the code caught the exception. Nothing that was written before it stays, nothing more is written, and the outer call throws that first failure, or returns it from the outermost `executeGraceful()`. An exception that the outer operation throws by itself reaches the caller as it is. A repeated key that the statement itself accepts (`upsertClause()`) is not a failure, and the rest goes on.

**Why.** With an outcome that each host defined, the same code saved half of the work with no host and nothing in Moodle, and no test of the application showed it. Moodle has no savepoint, so the rule that every host can keep is this one.

**What changes.** The inner part of the standalone composition is no longer a savepoint: it joins the outer transaction. Inside a transaction that the application began on the DBAL connection, a failure marks that transaction, and DBAL refuses its commit. The clause of the kit about the inner part is strict: the outer call answers with the same Throwable, nothing is saved, and no work after the commit runs. The kit also covers a write after the caught failure, and an inner part that ended well inside an outer one that failed.

**What stays out.** There is no operation for "an inner part that may fail alone". Moodle cannot offer it and no caller asks for it. It can be added later without a break.

## Amendment of 2026-12-06: the experimental tier is retired

**Decision.** Leadership decided that the libraries do not use `@experimental`: every decided type is stable. The framework has two stability levels, `@api` and `@internal`, and every type of the closed list moves to `@api`: `HostKernelInterface`, `FacadeLoaderInterface`, `ComponentNameResolverInterface`, `TransactionManagerInterface`, `ModuleLoaderInterface` and `ServiceLoaderInterface`. The adapters can then mark their own kernel bases, and the pieces that implement these ports, `@api` before 2.0.0. This amendment replaces the parts of this record that defined the tier or listed its members, and they are removed from it.

**The promotion rule becomes a 2.0.0 gate.** A host port's second independent implementation must exist before 2.0.0, with a named test in the implementing package. It no longer has to ship in the same release as the promotion. For a port with no kit piece, that named test stands for the kit test, the rule WP-006 already follows. The two ports that waited on it, `TransactionManagerInterface` and `ComponentNameResolverInterface`, got their WordPress implementations before this framework's 2.0.0-rc.15 (`WpTransactionManager` with `tests/Database/WpTransactionManagerTest`, `WpComponentNameResolver` with `tests/Runtime/WpComponentNameResolverTest`) and are in class B. `HostKernelInterface` and `FacadeLoaderInterface` move to class B: both adapters implement them (`Runtime\Kernel` and `Runtime\Loader\FacadeLoader` in Moodle, `Runtime\WpKernel` and `Runtime\WpFacadeLoader` in WordPress). `ModuleLoaderInterface` and `ServiceLoaderInterface` stay in class E, now with the `@api` promise. Class E means that the contract states only what every host shares.

**Contract text written down before the freeze.** The signatures, the camelCase parameter names and the return types are the ones the implementations already have. None changes in this release. These behaviours are now part of the contract:

- **`HostKernelInterface`.**
  - Guaranteed: `init()` is idempotent, and the adapter base keeps one instance per `static::class` (FW-016).
  - Host-defined, and stated by each adapter: whether `init()` throws on a boot failure, what `container()` does before `init()` (and which exception family it throws, if it throws), and when `handle()` may be called.
- **`FacadeLoaderInterface::getDefinitions()`.**
  - Each class is keyed by its unqualified name as declared (`ReflectionClass::getShortName()`), and keys compare byte for byte.
  - Two different classes with the same key are refused with a `LogicException` that names both. The same class found twice is not a collision.
  - The check runs when `getDefinitions()` runs, before `KernelPasses::register()`.
- **`TransactionManagerInterface`.**
  - Inside an open boundary (depth > 0), a failure in either method rethrows the same Throwable. Whether the inner work is undone on its own (a savepoint) or the enclosing transaction is doomed and can no longer commit is host-defined, and each adapter documents it (until the amendment of 2026-12-28: the whole transaction ends, on every host). A portable caller treats an inner failure as fatal to the enclosing transaction and does not catch it to continue. On success the inner work commits with the outermost boundary.
  - Only the outermost `executeGraceful()` returns the Throwable, after the rollback.
  - An operation must not return a Throwable: the boundary would commit and return it, and the caller could not tell it from a failure.
- **`ModuleLoaderInterface::getDefinitions()`.**
  - The five keys (`class` as `class-string<ModuleInterface>`, `slug`, `group`, `priority`, `hidden`) are the required minimum, and the row shape is open. The framework neither reads nor promises to pass on an extra key.
  - A MINOR never adds a required key; that is a MAJOR. The framework starts reading an extra key only by documenting it as optional, with a default.

**What enforces it.** `ExperimentalListTest` becomes a guard: it fails when an `@experimental` tag appears in `src/` or when `API-STABILITY.md` lists a type under "Experimental types". `PortMatrixTest` requires every port the framework owns to be `@api`, whatever its class.

**Consumer impact.**

- Both adapters align their facade loaders with the collision contract in follow-ups: the key is `ReflectionClass::getShortName()` and the same resolved class is not a collision. Today the Moodle adapter keys by file basename and keeps the first class, and the WordPress adapter compares class-strings as passed, so a leading backslash or a different case reads as a collision.
- The Moodle adapter's `TransactionManager` documents its host-defined nested behaviour (doomed transaction, no savepoint) in a follow-up.
- The WordPress adapter ships `WpTransactionManager` and `WpComponentNameResolver` with their named tests (done before this framework's 2.0.0-rc.15).
- Both adapters drop `@experimental` from their own lists and document the host-defined kernel behaviours.
- The demo and the boilerplates have no `@experimental` type left to avoid.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| The `@api` list is exactly the `@api` types in `src/` | `tests/Tooling/ApiStabilityListTest` | coded |
| No type has two stability annotations; no `@experimental` tag remains in `src/` (amendment of 2026-12-06) | `tests/Tooling/ExperimentalListTest` | coded |
| Every `Contract` interface and every kit-covered Symfony contract is in the port matrix with a class; every port the framework owns is `@api` (amendment of 2026-12-06) | `tests/Tooling/PortMatrixTest` | coded |
| Kit classes sit in a `Conformance` namespace under `src/`, are abstract, extend `TestCase`, have `final` test methods, and are not under `autoload-dev` | `tests/Architecture/ConformanceKitLayoutTest` | coded |
| No framework class depends on the `Conformance` layer | deptrac layer rule in `composer check:portability` | coded |
| Every kit class has one subclass in `tests/Conformance/` that passes on the OSS default or a fixture | `tests/Conformance/KitCoverageTest` | coded |
| Every kit class fails against a deliberately wrong fixture | `tests/Conformance/KitDetectsViolationsTest` | coded |
| Session storage kit | `tests/Conformance/HostSessionStorageDefaultsTest` | coded |
| CSRF verifier kit | `tests/Conformance/CsrfTokenVerifierDefaultsTest` | coded |
| CSRF verifier kit, the stateless hook's contract: a request that rides the cookie session never opens the hook, and a stateless request with an ambient credential stays on the origin check (`aCookieSessionKeepsTheStatelessHookClosed`, `anAmbientCredentialKeepsAStatelessRequestOnTheOriginCheck`); a host with a hook returns a request from `statelessRequest()` and overrides `withCookieSession()` | `tests/Conformance/CsrfTokenVerifierStatelessHookTest` | coded |
| CSRF verifier kit in the per-entry mode (`hostSessionIsPerEntry()`): the cookie opens no session on the stateless entry and does not change the verdict for another user's credential | `tests/Conformance/CsrfTokenVerifierPerEntryHookTest` | coded |
| Access kit | `tests/Conformance/AccessDefaultsTest` | coded |
| The access-order kit drives the kernel `createKernel()` returns, and a host kernel without the access listener fails its order clauses | `tests/Conformance/AccessInvariantHostKernelTest` | coded |
| Mail transport kit | `tests/Conformance/MailTransportDefaultsTest` | coded |
| HTTP decorator kit (SSRF, `resolve` on every hop) | `tests/Conformance/HttpClientDecoratorDefaultsTest` | coded |
| Cache adapter kit | `tests/Conformance/CacheAdapterDefaultsTest` | coded |
| Translator kit (`trans()` and `has()`) | `tests/Conformance/TranslatorDefaultsTest` | coded |
| Emitter kit | `tests/Conformance/ResponseEmitterDefaultsTest` | coded |
| Connection and dialect kit | `tests/Conformance/ConnectionDialectDefaultsTest` | coded |
| The connection kit hands the logical table name to the query builder and the physical one to raw SQL | `tests/Conformance/ConnectionDialectPrefixedTablesTest` | coded |
| The access kit's id type clause runs on the id types the host declares | `tests/Conformance/AccessIntegerIdsOnlyTest`, `tests/Conformance/AccessStringIdsOnlyTest` | coded |
| Config kit | `tests/Conformance/ConfigResolverDefaultsTest` | coded |
| Transaction manager kit | `tests/Conformance/TransactionManagerDefaultsTest` | coded |
| Filesystem kit | `tests/Conformance/FilesystemDefaultsTest` | coded |
| Version tracker kit | `tests/Conformance/VersionTrackerDefaultsTest` | coded |
| User context kit | `tests/Conformance/UserContextResolverDefaultsTest` | coded |
| Maintenance gate kit | `tests/Conformance/MaintenanceGateDefaultsTest` | coded |
| Hookfile loader kit | `tests/Conformance/HookfileLoaderDefaultsTest` | coded |
| Failed-module registry kit (`has()` and the shape of `all()`) | `tests/Conformance/FailedModuleRegistryDefaultsTest` | coded |
| Loader failure policy kit (an isolated failure skips the rest of its module and no other; a failure not isolated propagates) | `tests/Conformance/LoaderFailurePolicyDefaultsTest` | coded |
| Host component context kit | `tests/Conformance/HostComponentContextDefaultsTest` | coded |
| Bootstrap kit | `tests/Conformance/BootstrapDefaultsTest` | coded |
| Host receiver kit | `tests/Conformance/HostReceiverDefaultsTest` | coded |
| Host task failure kit | `tests/Conformance/HostTaskFailureSemanticsDefaultsTest` | coded |
| Durable failure transport kit | `tests/Conformance/DurableFailureTransportDefaultsTest` | coded |
| Router surface: signatures, empty `methods` means any method, the three exceptions, never `''`, `UrlGeneratorInterface` and `RequestContextAwareInterface`; extends `Http\Routing\Conformance\RouterSignatureConformanceTestCase` on a fixture router in `tests/Conformance/Fixture/` | `tests/Conformance/RouterSignatureDefaultsTest` | coded |

## Consumer impact

- **The proprietary core:** extends the failed-module registry kit and the loader failure policy kit on its host registry and its distribution-tier policy, next to its own tests.

- **middag-io/moodle:**
  - extends the failed-module registry kit on `Runtime\Kernel`, its registry of failed modules;
  - runs the CSRF verifier kit on the sesskey verifier with `hostSessionIsPerEntry()` true: its stateless entry (`NO_MOODLE_COOKIES`, `WS_SERVER`) never reads the session cookie, which its storage proves;
  - labels its own ports by the same classes. Its `RouterInterface` keeps `register()` with the `$methods` argument and an empty list meaning any method (not GET), `generateUrl()` that throws, implements `UrlGeneratorInterface`, and makes `getContext()` return a non-null `RequestContext`;
  - adds one `final` subclass per kit piece it implements: session storage, CSRF verifier (sesskey), access, mail transport, HTTP decorator with its guard and a resolver seam, MUC cache adapter, translator, emitter, connection and dialect, config, filesystem, version tracker, user context, maintenance gate, hookfile loader, host component context, bootstrap, host receiver, host task failure, router;
  - runs the user context kit in a request (`MoodleUserContextConformanceTest`) and, for system work, in each context where Moodle holds a process user: the CLI (`MoodleUserContextCliConformanceTest`), a scheduled task (`MoodleUserContextScheduledTaskConformanceTest`) and an upgrade (`MoodleUserContextUpgradeConformanceTest`);
- **middag-io/wordpress:**
  - implements the same router surface (it has no `$methods` argument today) and extends the router kit;
  - implements the framework ports for parity with Moodle, `TransactionManagerInterface` and `ComponentNameResolverInterface` included (amendment of 2026-12-06; done before this framework's 2.0.0-rc.15);
  - extends the kit for the pieces it implements: session storage (over its own persistence), CSRF verifier (nonce), access, mail transport, HTTP decorator (CA bundle, `https_ssl_verify`, `wp_http_validate_url`), cache adapter (object cache or transients, never a per-request cache alone), translator, emitter, connection and dialect, config, filesystem, version tracker, user context, maintenance gate, hookfile loader, host component context, bootstrap, host receiver, host task failure, router;
  - runs the user context kit with WP-Cron as the system work (`WpUserContextConformanceTest`) and with WP-CLI in isolated processes (`WpUserContextCliConformanceTest`), both with integer user ids (`supportsStringIds()` false);
  - labels `TransactionManagerInterface` and `ComponentNameResolverInterface` in its matrix as class B.
- **Demo:**
  - `domain/` depends only on class A and C ports through their Symfony contracts or framework interfaces, never on a class D concept or an `@experimental` type;
  - the same three-target suite runs the kit on the standalone defaults.
- **Boilerplates:**
  - neither type-hints an `@experimental` type.
