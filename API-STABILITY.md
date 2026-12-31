# API Stability

This document defines what is public and supported in `middag-io/framework`,
so downstream packages — the OSS adapters (`middag-io/moodle`,
`middag-io/wordpress`), `middag-io/ui`, and proprietary consumers built on
top — can depend on the framework without guessing.

The support rules of the whole library family (lifecycle, what each release
may carry, the previous-MAJOR line and the compatibility matrix of each MAJOR)
live on
[Versioning and compatibility](https://docs.middag.dev/libraries/reference/versioning-and-compatibility).
This file lists the framework's public surface and points there for the rest.

## Stability levels

Every type carries a class-level annotation that states its stability:

| Annotation | Meaning |
|---|---|
| `@api` | **Public, supported surface.** You may call, instantiate, type-hint and catch these, implement an `@api` interface, and extend an `@api` class that is not `final`. Changes follow the versioning rules below; [Extending](#extending) says what each use is promised. |
| `@internal` | **Implementation detail.** May change or be removed in any release, including patches. Do not depend on these from outside the framework. |

A type carries exactly one of the two annotations. If a type has none, treat it as `@internal`; `tests/Tooling/ApiStabilityListTest.php` fails when a type in `src/` has no mark or has two.

There is no experimental tier (FW-024, amendment of 2026-12-06): `tests/Tooling/ExperimentalListTest.php` fails when an `@experimental` tag appears in `src/`.

The `Conformance` namespaces (`src/<Concern>/Conformance/`) are test kits for host adapters: they ship in `src/` on purpose so that an adapter's own test suite can extend them, they need `phpunit/phpunit` (a `suggest` entry), and production code never loads them.

## What the support covers

- **Covered:** the classes, interfaces, enums, attributes and functions tagged
  `@api` — the interfaces under each concern's `Contract/` sub-namespace, plus
  the exported `@api` classes (value objects, OSS default implementations,
  base classes).
- **Not covered:** anything tagged `@internal` or untagged, private and
  protected members of `@internal` types, test helpers, and the layout of
  `src/` beyond the `@api` types. These may change in any release.
- **Not shipped:** MIDDAG domain base classes and utility bags.
  `Persistence\Contract\EntityInterface` is the generic contract here;
  `AbstractEntity`, `AbstractValueObject`, MIDDAG formatting helpers and
  validators belong to the proprietary layer. Faker helpers and generic
  validator packages are not framework API.

**What is public.** A type is public when the code of a plugin or of an
application calls it, extends it or receives it. A type that only the library
connects is `@internal`. In doubt, it is public.

**A class that only the kernel builds.** A listener or a value resolver of the
framework may be public because an application uses its name, its constants, its
event or its priority. Its constructor is `@internal`: get the object from the
container, never with `new`.

**The result is part of the promise,** as the name and the shape are: what a
public piece answers, the value when nobody gives one, what it saves, and what it
accepts and refuses. The speed, the words of a message that a person reads and a
new field are not.

If you need behaviour exposed only by an `@internal` symbol, open an issue to
have it promoted rather than reaching in. Promoting a symbol to `@api` is an
additive change that ships in a MINOR.

## Process-wide state

The framework keeps process-wide static state only at the points of a closed list (FW-016): the facade container, the Inertia configuration and shared props, the Model resolvers, the host identity (`HostContext`) and a few others, each with a seam to set and reset it. Several plugins can share one PHP process on a host (Moodle, WordPress), and they share the framework classes:

- **Each plugin boots its own kernel.** It declares its own facade slot, Model slot (`OwnsModelSlot`) and component context, writes the Inertia state only through `InertiaRequestListener` on the request it serves, and never reads `HostContext`. The unscoped slots serve the standalone runtime, which runs one application per process.
- **One library version per site.** Every plugin on a site must run the same versions of the `middag-io/*` libraries and the same minor of the `symfony/*` packages. Namespace-prefixed (scoped) copies are not supported.
- **A mismatch is reported, not prevented.** `LibraryVersionGuard` compares the Composer metadata of every registered vendor directory and reports a difference through the host adapter's notice channel, which only the site administrator sees. The plugin keeps running on the loaded classes.

## Lifecycle

- **`2.0.0` is the first supported release.** Support starts there.
- **[`UPGRADING.md`](UPGRADING.md) starts at `2.0.0`.** The `CHANGELOG`
  continues across the cut.

## Versioning from `2.0.0`

From `2.0.0`, the open-source `middag-php-*` libraries (`ui`, `framework`, `moodle`, `wordpress` and the `demo-standalone` example) share the MAJOR version. MINOR and PATCH releases are per library. Each library requires its siblings with `^2.N`, where `N` is the lowest MINOR it needs, so Composer installs a compatible set. When a framework release is known to break an older adapter release, the framework declares a Composer `conflict` entry for that adapter range; that is the mechanism for the reverse direction of `^2.N`. Require each package you import with `^2.0`, or with the MINOR whose features you use.

| Part | May carry |
|---|---|
| PATCH | Fixes only, per library. Never a change to the `@api` surface. |
| MINOR | Additive `@api` changes (new contracts, promoted symbols, a new optional parameter on a `final` class). Never a break for a caller; see [Extending](#extending) for implementers and subclasses. |
| MAJOR | Breaking `@api` changes, following [Deprecation](#deprecation), and a new result for everybody. |

A PATCH carries fixes only. A MINOR carries additive `@api` changes. A MAJOR carries breaking `@api` changes, following [Deprecation](#deprecation).

### Extending

- **Using never breaks in a MINOR.** Calling, instantiating, type-hinting and catching an `@api` type keep working across MINOR and PATCH releases.
- **Implementing and extending bind both sides.** For an `@api` interface, or an `@api` class that is not `final`, a new method or a new parameter on an overridable method (even an optional one) is a **MAJOR** change. A new optional parameter is a MINOR change only on a `final` class, its constructor included.
- **Concrete classes are `final` by default.** The classes open to extension are the named extension points, and they carry the full promise above: the abstract base classes, `Http\DefaultExceptionRenderer`, the `Exception\Middag*Exception` hierarchy, `Database\MysqlSqlDialect` and `Database\Schema\MysqlMigrationRunner`. `Shared\Util\Debug` and `Shared\Util\Environment` are not `final`, but they are not extension points and carry no promise for a subclass: the adapters call them directly.
- **Adapter wrappers carry the full promise.** In the adapters (`middag-io/moodle`, `middag-io/wordpress`), an `@api` class that wraps a host API is an extension point only where the adapter names it as one, and it carries the full `@api` promise. When the host changes that API, a MINOR adds the new form and marks the old one `@deprecated`, naming the replacement; the old form stays until a MAJOR. The rare exception, for when the host itself breaks, is in [When a host breaks](https://docs.middag.dev/libraries/reference/versioning-and-compatibility#when-a-host-breaks). Each adapter names its own extension points in its `API-STABILITY.md`.
- **One rare exception.** When the host itself breaks and there is no way to keep the old form, the break may ship outside a MAJOR. It is always announced in the official documentation, with what to change in the code.
- **Parameter names.** Parameter names of `@api` methods are part of the contract: callers may pass named arguments, so renaming a parameter is a breaking change.

### A change of the result

- **An improvement that changes the result arrives turned off,** in a MINOR. The changelog says what changes and how to turn it on. It becomes the default only in a MAJOR.
- **A correction does not wait.** The correction of a defect or of a security failure holds for everybody at once, and the changelog says it. It is a defect when the documentation or a test says that the result should be another.
- **A limit that is written in the documentation is the result of today.** To take it away is an improvement, and it arrives turned off. A security failure holds at once, always.
- **What only adds needs no option.**

### The family rule

Only the MAJOR is shared across the libraries. A platform floor (the lowest PHP version or the lowest Symfony line) rises only in a MAJOR. Support for a new PHP version or a new Symfony LTS line is added in a MINOR.

### Enum evolution

Not every `@api` enum can grow in a MINOR. It depends on what code does with a value it does not know. This mirrors the policy of
[`middag-io/ui`](https://github.com/middag-io/middag-php-ui/blob/main/API-STABILITY.md).

- **Control enums** drive behavior or are matched exhaustively, and the framework rejects an unknown value instead of guessing. Adding a value to one is a **MAJOR** change. The framework's control enums are `Bus\Enum\OnLost`, `Bus\Schedule\RecurrenceKind`, `Http\Security\AccessDefault`, `Http\Security\AccessOutcome`, `Http\Security\AccessSource`, `Http\Session\SessionTarget`, `Kernel\Enum\ConfigSource`, `Logging\Enum\LogLevel` (the PSR-3 level set), `Privacy\StoredMessageState`, `Runtime\NoAuthenticator`, `Security\Enum\SignatureEncoding`, `Shared\Enum\DebugMode` and `Shared\Enum\Operator` (compiled to SQL; an unknown operator is refused).
- **Open enums** reach a consumer that falls back to a safe default for a value it does not know. Adding a value to one is a **MINOR** change. The framework's open enums are `Database\Enum\Capability`, where every implementer of `ConnectionAdapterInterface` answers `false` for a case it does not know, and `Privacy\StoredMessageKept`, where who writes the export keeps an answer for a reason it does not know. A new open enum must say so in its docblock.
- **Removing or renaming a value** of any enum is always a **MAJOR** change.

## Deprecation

A removal or incompatible change of an `@api` element ships only in a MAJOR. Where possible it is announced first in a MINOR of the current MAJOR: the element carries `@deprecated` naming its replacement, the changelog lists it, and code that still runs emits an `E_USER_DEPRECATED` notice where PHP can raise one. A change that cannot be deprecated in place, such as a new abstract method on an interface or a changed signature, ships in a MAJOR with an entry in `UPGRADING.md`.

## Support and dependency policy

These rules restate the normative [Versioning and compatibility](https://docs.middag.dev/libraries/reference/versioning-and-compatibility) and [Platform](https://docs.middag.dev/libraries/reference/platform) pages; where they differ, the hub pages win.

- **Support follows upstream.** Symfony support follows upstream: a Symfony line is supported while Symfony maintains it. The Symfony range does not narrow within `2.x`: a Symfony 8.x minor line that Symfony no longer maintains stays installable from the range, but it is unsupported and CI does not run it.
- **Dependency floors.** A platform floor (the lowest PHP version or the lowest Symfony line) rises only in a MAJOR. Support for a new PHP version or a new Symfony LTS line is added in a MINOR, once CI runs it. Any other dependency floor (the lowest version a library accepts of a dependency, sibling libraries included) rises only in a MINOR of that library, never in a PATCH.
- **Symfony types in `@api` signatures** (`Request`, `Response`, the routing and messenger types) are part of the contract within the declared Symfony range (`^7.4 || ^8.1`).

## Support

Fixes go to the latest MINOR of the current MAJOR, as PATCH releases. What a previous MAJOR receives after the next one ships, and for how long, is in [Versioning and compatibility](https://docs.middag.dev/libraries/reference/versioning-and-compatibility).

## Releases and contributing

Releases are cut by release-please from Conventional Commits. The contributor rules, the version check included, are in [`CONTRIBUTING.md`](CONTRIBUTING.md).

## The public surface

Every type tagged `@api` in `src/`, by concern. `tests/Tooling/ApiStabilityListTest.php` fails when this list and the tags in `src/` differ.

### Bus

- `Middag\Framework\Bus\Attribute\RecurringCommand`
- `Middag\Framework\Bus\Attribute\Delivery`
- `Middag\Framework\Bus\Command\CommandSerializer`
- `Middag\Framework\Bus\Conformance\ConformanceCommand`
- `Middag\Framework\Bus\Conformance\ConformanceCommandHandler`
- `Middag\Framework\Bus\Conformance\DurableFailureTransportConformanceTestCase`
- `Middag\Framework\Bus\Conformance\HostReceiverConformanceTestCase`
- `Middag\Framework\Bus\Conformance\HostTaskFailureSemanticsConformanceTestCase`
- `Middag\Framework\Bus\Conformance\RecurringTurnConformanceTestCase`
- `Middag\Framework\Bus\Conformance\RecurringTurnStoreConformanceTestCase`
- `Middag\Framework\Bus\Conformance\UserContextResolverConformanceTestCase`
- `Middag\Framework\Bus\Context\UserContextStamp`
- `Middag\Framework\Bus\Context\Impersonation`
- `Middag\Framework\Bus\Context\FirstDispatchStamp`
- `Middag\Framework\Bus\Context\RequestIdStamp`
- `Middag\Framework\Bus\Contract\CommandInterface`
- `Middag\Framework\Bus\Contract\DeliveryTimeInterface`
- `Middag\Framework\Bus\Contract\RecurringTurnInterface`
- `Middag\Framework\Bus\Contract\RecurringTurnStoreInterface`
- `Middag\Framework\Bus\Contract\UserContextResolverInterface`
- `Middag\Framework\Bus\DependencyInjection\BusOptions`
- `Middag\Framework\Bus\DeliveryPolicies`
- `Middag\Framework\Bus\DeliveryPolicy`
- `Middag\Framework\Bus\Enum\OnLost`
- `Middag\Framework\Bus\DependencyInjection\DurableFailureTransports`
- `Middag\Framework\Bus\DependencyInjection\MessengerAutoconfiguration`
- `Middag\Framework\Bus\Console\ConsumeMessagesCommand`
- `Middag\Framework\Bus\Console\RunRecurringCommand`
- `Middag\Framework\Bus\DependencyInjection\MessengerConfigurator`
- `Middag\Framework\Bus\DependencyInjection\MessengerConsoleCommands`
- `Middag\Framework\Bus\DependencyInjection\MessengerDefinitions`
- `Middag\Framework\Bus\DependencyInjection\MessengerOptions`
- `Middag\Framework\Bus\DependencyInjection\MessengerTopology`
- `Middag\Framework\Bus\DependencyInjection\RecurringCommandPass`
- `Middag\Framework\Bus\DependencyInjection\TransportDeclaration`
- `Middag\Framework\Bus\DependencyInjection\TransportOptions`
- `Middag\Framework\Bus\MessageBusFactory`
- `Middag\Framework\Bus\Middleware\ProfilingMiddleware`
- `Middag\Framework\Bus\NullUserContextResolver`
- `Middag\Framework\Bus\Schedule\QueuedTurns`
- `Middag\Framework\Bus\Schedule\RecurrenceKind`
- `Middag\Framework\Bus\Schedule\RecurringCommandCatalog`
- `Middag\Framework\Bus\Schedule\RecurringCommandDeclaration`
- `Middag\Framework\Bus\Transport\DoctrineTransportFactory`
- `Middag\Framework\Bus\Transport\DurableFailureTransportFactoryInterface`
- `Middag\Framework\Bus\Worker\StopWorkerWhenIdleListener`
- `Middag\Framework\Bus\Worker\WorkerFactory`
- `Middag\Framework\Bus\Worker\WorkerRunOptions`
- `Middag\Framework\Bus\Worker\WorkerServices`

### Cache

- `Middag\Framework\Cache\AreaCache`
- `Middag\Framework\Cache\CacheArea`
- `Middag\Framework\Cache\CacheBindings`
- `Middag\Framework\Cache\Conformance\CacheAdapterConformanceTestCase`

### Database

- `Middag\Framework\Database\AfterCommitQueue`
- `Middag\Framework\Database\OutsideInTransactionException`
- `Middag\Framework\Database\Attribute\Column`
- `Middag\Framework\Database\Attribute\Index`
- `Middag\Framework\Database\Attribute\Key`
- `Middag\Framework\Database\Attribute\Table`
- `Middag\Framework\Database\Conformance\ConnectionDialectConformanceTestCase`
- `Middag\Framework\Database\Conformance\SchemaIndexConformanceTestCase`
- `Middag\Framework\Database\Conformance\TransactionManagerConformanceTestCase`
- `Middag\Framework\Database\Conformance\VersionTrackerConformanceTestCase`
- `Middag\Framework\Database\Contract\ConnectionAdapterInterface`
- `Middag\Framework\Database\Contract\ConnectionInterface`
- `Middag\Framework\Database\Contract\RecordConnectionInterface`
- `Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface`
- `Middag\Framework\Database\Contract\SqlDialectInterface`
- `Middag\Framework\Database\Contract\TransactionManagerInterface`
- `Middag\Framework\Database\Contract\VersionTrackerInterface`
- `Middag\Framework\Database\Enum\Capability`
- `Middag\Framework\Database\MysqlSqlDialect`
- `Middag\Framework\Database\PdoConnectionAdapter`
- `Middag\Framework\Database\PostgresSqlDialect`
- `Middag\Framework\Database\PrefixingSqlDialect`
- `Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter`
- `Middag\Framework\Database\Schema\MigrationRunner`
- `Middag\Framework\Database\Schema\MysqlMigrationRunner`
- `Middag\Framework\Database\Schema\MysqlSchemaBuilderAdapter`
- `Middag\Framework\Database\Schema\MysqlVersionTracker`
- `Middag\Framework\Database\Schema\SchemaAttributeReader`
- `Middag\Framework\Database\Schema\SchemaBuilder`
- `Middag\Framework\Database\Schema\SqliteSchemaBuilderAdapter`
- `Middag\Framework\Database\StandardSqlDialect`

### Exception

- `Middag\Framework\Exception\ErrorCode`
- `Middag\Framework\Exception\MiddagAuthenticationException`
- `Middag\Framework\Exception\MiddagAuthorizationException`
- `Middag\Framework\Exception\MiddagCsrfTokenMismatchException`
- `Middag\Framework\Exception\MiddagDomainException`
- `Middag\Framework\Exception\MiddagException`
- `Middag\Framework\Exception\MiddagInfrastructureException`
- `Middag\Framework\Exception\MiddagLifecycleViolationException`
- `Middag\Framework\Exception\MiddagConflictException`
- `Middag\Framework\Exception\MiddagDuplicateRecordException`
- `Middag\Framework\Exception\MiddagNotFoundException`
- `Middag\Framework\Exception\MiddagPersistenceException`
- `Middag\Framework\Exception\MiddagValidationException`

### Filesystem

- `Middag\Framework\Filesystem\Conformance\FilesystemConformanceTestCase`
- `Middag\Framework\Filesystem\Contract\FilesystemInterface`
- `Middag\Framework\Filesystem\Contract\OpenFileInterface`
- `Middag\Framework\Filesystem\LocalFilesystem`
- `Middag\Framework\Filesystem\ContentsChangedException`
- `Middag\Framework\Filesystem\DigestMismatchException`
- `Middag\Framework\Filesystem\UnsafeStoreException`

### Form

- `Middag\Framework\Form\AbstractForm`
- `Middag\Framework\Form\Attribute\Field`
- `Middag\Framework\Form\ChoiceContext`
- `Middag\Framework\Form\Conformance\EntitySourceConformanceTestCase`
- `Middag\Framework\Form\Contract\EntitySourceInterface`
- `Middag\Framework\Form\Contract\FormValidatorInterface`
- `Middag\Framework\Form\EntitySourceRegistry`
- `Middag\Framework\Form\FieldFactory`
- `Middag\Framework\Form\Field\AbstractField`
- `Middag\Framework\Form\Field\DateField`
- `Middag\Framework\Form\Field\DurationField`
- `Middag\Framework\Form\Field\EntityPickerField`
- `Middag\Framework\Form\Field\FileField`
- `Middag\Framework\Form\Field\FloatField`
- `Middag\Framework\Form\Field\GenericField`
- `Middag\Framework\Form\Field\IntField`
- `Middag\Framework\Form\Field\RadioField`
- `Middag\Framework\Form\Field\SelectField`
- `Middag\Framework\Form\Field\StaticField`
- `Middag\Framework\Form\Field\TextField`
- `Middag\Framework\Form\Field\TextareaField`
- `Middag\Framework\Form\Renderer\RendererRegistry`
- `Middag\Framework\Form\Schema\FieldSchemaReader`

### Http

- `Middag\Framework\Http\ArgumentResolver\FormValueResolver`
- `Middag\Framework\Http\Attribute\Auth`
- `Middag\Framework\Http\Attribute\Cors`
- `Middag\Framework\Http\Attribute\Csrf`
- `Middag\Framework\Http\Attribute\Middleware`
- `Middag\Framework\Http\Auth\CapabilityReference`
- `Middag\Framework\Http\Auth\CapabilityRequirement`
- `Middag\Framework\Http\Auth\DeclarationScope`
- `Middag\Framework\Http\Auth\RequirementScope`
- `Middag\Framework\Http\Auth\SessionAuthenticator`
- `Middag\Framework\Http\Auth\SessionCapabilityChecker`
- `Middag\Framework\Http\Auth\SessionUserContextResolver`
- `Middag\Framework\Http\Client\Conformance\HttpClientDecoratorConformanceTestCase`
- `Middag\Framework\Http\Client\DefaultDestinationGuard`
- `Middag\Framework\Http\Client\DestinationGuardInterface`
- `Middag\Framework\Http\Client\GuardedHttpClient`
- `Middag\Framework\Http\Client\ProxyResolvingDestinationGuardInterface`
- `Middag\Framework\Http\Client\RequestIdHttpClient`
- `Middag\Framework\Http\Client\UnknownOutcomeException`
- `Middag\Framework\Http\Conformance\ResponseEmitterConformanceTestCase`
- `Middag\Framework\Http\Contract\AuthenticatorInterface`
- `Middag\Framework\Http\Contract\CapabilityCheckerInterface`
- `Middag\Framework\Http\Contract\CapabilityDefinitionInterface`
- `Middag\Framework\Http\Contract\CapabilitySourceInterface`
- `Middag\Framework\Http\Contract\ContainerAwareInterface`
- `Middag\Framework\Http\Contract\ControllerInterface`
- `Middag\Framework\Http\Contract\DeclaresCapabilitiesInterface`
- `Middag\Framework\Http\Contract\DeferrableInterface`
- `Middag\Framework\Http\Contract\ExceptionRendererInterface`
- `Middag\Framework\Http\Contract\FormRequestInterface`
- `Middag\Framework\Http\Contract\IgnoreFirstLoadInterface`
- `Middag\Framework\Http\Contract\MergeableInterface`
- `Middag\Framework\Http\Contract\RequestHandlingInterface`
- `Middag\Framework\Http\Contract\ResponseEmitterInterface`
- `Middag\Framework\Http\Contract\RouteLoaderInterface`
- `Middag\Framework\Http\Contract\RouteMiddlewareInterface`
- `Middag\Framework\Http\Contract\SessionGenerationStoreInterface`
- `Middag\Framework\Http\Controller\AbstractApiController`
- `Middag\Framework\Http\Controller\AbstractController`
- `Middag\Framework\Http\Controller\ApiResponses`
- `Middag\Framework\Http\DefaultExceptionRenderer`
- `Middag\Framework\Http\EventListener\ControllerLifecycleListener`
- `Middag\Framework\Http\EventListener\ControllerResultListener`
- `Middag\Framework\Http\EventListener\CorsListener`
- `Middag\Framework\Http\EventListener\InertiaResponseListener`
- `Middag\Framework\Http\EventListener\RefuseController`
- `Middag\Framework\Http\EventListener\RouteAccessListener`
- `Middag\Framework\Http\EventListener\RouteMiddlewareListener`
- `Middag\Framework\Http\FatalErrorHandler`
- `Middag\Framework\Http\HttpClientFactory`
- `Middag\Framework\Http\HttpKernelFactory`
- `Middag\Framework\Http\Inertia\DeferProp`
- `Middag\Framework\Http\Inertia\InertiaAdapter`
- `Middag\Framework\Http\Inertia\InertiaConfiguration`
- `Middag\Framework\Http\Inertia\InertiaFactory`
- `Middag\Framework\Http\Inertia\InertiaManager`
- `Middag\Framework\Http\Inertia\InertiaRequestListener`
- `Middag\Framework\Http\Inertia\InertiaResponse`
- `Middag\Framework\Http\Inertia\InertiaVersionManager`
- `Middag\Framework\Http\Inertia\MergeProp`
- `Middag\Framework\Http\Inertia\OptionalProp`
- `Middag\Framework\Http\Inertia\SharedPropsProviderInterface`
- `Middag\Framework\Http\Inertia\XsrfCookieListener`
- `Middag\Framework\Http\Middleware\AbstractRouteMiddleware`
- `Middag\Framework\Http\Middleware\MiddlewareDispatcher`
- `Middag\Framework\Http\Psr15\Psr15RequestHandler`
- `Middag\Framework\Http\Request\AbstractFormRequest`
- `Middag\Framework\Http\Request\ExpectsJson`
- `Middag\Framework\Http\Request\RequestPayload`
- `Middag\Framework\Http\Response\FileResponse`
- `Middag\Framework\Http\Routing\ActionAttributeReader`
- `Middag\Framework\Http\Routing\ActionPath`
- `Middag\Framework\Http\Routing\Conformance\RouterSignatureConformanceTestCase`
- `Middag\Framework\Http\Routing\RouteEnvironment`
- `Middag\Framework\Http\Routing\RouteLoader`
- `Middag\Framework\Http\Routing\RouteMiddlewareStack`
- `Middag\Framework\Http\Routing\RouterUrlResolver`
- `Middag\Framework\Http\SapiResponseEmitter`
- `Middag\Framework\Http\Security\AbstractCsrfTokenVerifier`
- `Middag\Framework\Http\Security\AccessDefault`
- `Middag\Framework\Http\Security\AccessGate`
- `Middag\Framework\Http\Security\AccessOutcome`
- `Middag\Framework\Http\Security\AccessRequirementReader`
- `Middag\Framework\Http\Security\AccessRequirements`
- `Middag\Framework\Http\Security\AccessSource`
- `Middag\Framework\Http\Security\Conformance\AccessConformanceFixture`
- `Middag\Framework\Http\Security\Conformance\AccessConformanceTestCase`
- `Middag\Framework\Http\Security\Conformance\AccessInvariantConformanceTestCase`
- `Middag\Framework\Http\Security\Conformance\CsrfTokenVerifierConformanceTestCase`
- `Middag\Framework\Http\Security\Conformance\UnknownCapabilityDeniesConformanceTestCase`
- `Middag\Framework\Http\Security\Contract\HostLoginPolicyInterface`
- `Middag\Framework\Http\Security\CsrfTokenShareListener`
- `Middag\Framework\Http\Security\CsrfTokenVerifierFactory`
- `Middag\Framework\Http\Security\CsrfTokenVerifierInterface`
- `Middag\Framework\Http\Security\RequestOriginChecker`
- `Middag\Framework\Http\Security\RouteAccessReport`
- `Middag\Framework\Http\Security\RouteAccessRow`
- `Middag\Framework\Http\Security\SafeRequest`
- `Middag\Framework\Http\Security\SessionCsrfTokenStorage`
- `Middag\Framework\Http\Security\SymfonyCsrfTokenVerifier`
- `Middag\Framework\Http\Security\TargetPath`
- `Middag\Framework\Http\Session\Conformance\HostSessionStorageConformanceTestCase`
- `Middag\Framework\Http\Session\DatabaseSessionGenerationStore`
- `Middag\Framework\Http\Session\FlashShareListener`
- `Middag\Framework\Http\Session\FlashedErrors`
- `Middag\Framework\Http\Session\HostSession`
- `Middag\Framework\Http\Session\HostSessionInactiveException`
- `Middag\Framework\Http\Session\HostSessionOwnedException`
- `Middag\Framework\Http\Session\HostSessionStorage`
- `Middag\Framework\Http\Session\RequestSessionListener`
- `Middag\Framework\Http\Session\SaveSessionListener`
- `Middag\Framework\Http\Session\SessionCacheControlListener`
- `Middag\Framework\Http\Session\SessionOptionsResolver`
- `Middag\Framework\Http\Session\SessionRegenerationFailedException`
- `Middag\Framework\Http\Session\SessionStorageFactory`
- `Middag\Framework\Http\Session\SessionTarget`

### Kernel

- `Middag\Framework\Kernel\Bootstrap\BootIsolateFailurePolicy`
- `Middag\Framework\Kernel\Bootstrap\EnvConfigResolver`
- `Middag\Framework\Kernel\Bootstrap\FileMaintenanceGate`
- `Middag\Framework\Kernel\Bootstrap\NullMaintenanceGate`
- `Middag\Framework\Kernel\Conformance\BootstrapConformanceTestCase`
- `Middag\Framework\Kernel\Conformance\ConfigResolverConformanceTestCase`
- `Middag\Framework\Kernel\Conformance\FailedModuleRegistryConformanceTestCase`
- `Middag\Framework\Kernel\Conformance\HookfileLoaderConformanceTestCase`
- `Middag\Framework\Kernel\Conformance\HostComponentContextConformanceTestCase`
- `Middag\Framework\Kernel\Conformance\LoaderFailurePolicyConformanceTestCase`
- `Middag\Framework\Kernel\Conformance\MaintenanceGateConformanceTestCase`
- `Middag\Framework\Kernel\Conformance\ServiceLoaderConformanceTestCase`
- `Middag\Framework\Kernel\ContainerFactory`
- `Middag\Framework\Kernel\Container\EventDispatcherRegistrar`
- `Middag\Framework\Kernel\Container\HostVisibilityPass`
- `Middag\Framework\Kernel\Container\KernelPasses`
- `Middag\Framework\Kernel\Container\TestServiceContainerPass`
- `Middag\Framework\Kernel\ConfigOrigin`
- `Middag\Framework\Kernel\Contract\BootFailurePolicyInterface`
- `Middag\Framework\Kernel\Contract\BootstrapInterface`
- `Middag\Framework\Kernel\Contract\ComponentNameResolverInterface`
- `Middag\Framework\Kernel\Contract\ConfigResolverInterface`
- `Middag\Framework\Kernel\Contract\FacadeInterface`
- `Middag\Framework\Kernel\Contract\FacadeLoaderInterface`
- `Middag\Framework\Kernel\Contract\FailedModuleRegistryInterface`
- `Middag\Framework\Kernel\Contract\HookManagerInterface`
- `Middag\Framework\Kernel\Contract\HookRegisterInterface`
- `Middag\Framework\Kernel\Contract\HookfileLoaderInterface`
- `Middag\Framework\Kernel\Contract\HostComponentContextInterface`
- `Middag\Framework\Kernel\Contract\HostEventBridgeInterface`
- `Middag\Framework\Kernel\Contract\HostKernelInterface`
- `Middag\Framework\Kernel\Contract\LoaderFailurePolicyInterface`
- `Middag\Framework\Kernel\Contract\LoaderInterface`
- `Middag\Framework\Kernel\Contract\MaintenanceGateInterface`
- `Middag\Framework\Kernel\Contract\ModuleInterface`
- `Middag\Framework\Kernel\Contract\ModuleLoaderInterface`
- `Middag\Framework\Kernel\Contract\ServiceLoaderInterface`
- `Middag\Framework\Kernel\Facade\AbstractFacade`
- `Middag\Framework\Kernel\Facade\FacadeSwapPass`
- `Middag\Framework\Kernel\Facade\HookFacade`
- `Middag\Framework\Kernel\Enum\ConfigSource`
- `Middag\Framework\Kernel\FrameworkDefaults`
- `Middag\Framework\Kernel\HostContext`
- `Middag\Framework\Kernel\Loader\HookfileLoader`
- `Middag\Framework\Kernel\Manager\HookManager`
- `Middag\Framework\Kernel\Module\AbstractHookRegister`
- `Middag\Framework\Kernel\Module\AbstractModule`
- `Middag\Framework\Kernel\Module\ModuleLoader`
- `Middag\Framework\Kernel\ServiceDiscovery`
- `Middag\Framework\Kernel\ShutdownCleanup`
- `Middag\Framework\Kernel\Version\LibraryVersionGuard`
- `Middag\Framework\Kernel\Version\LibraryVersionMismatch`
- `Middag\Framework\Kernel\Version\LibraryVersionNoticeInterface`
- `Middag\Framework\Kernel\Version\NullLibraryVersionNotice`

### Logging

- `Middag\Framework\Logging\Attribute\LogChannel`
- `Middag\Framework\Logging\CleanLogsCommand`
- `Middag\Framework\Logging\Contract\ActorResolverInterface`
- `Middag\Framework\Logging\Contract\OriginResolverInterface`
- `Middag\Framework\Logging\Contract\SecretRedactorInterface`
- `Middag\Framework\Logging\DebugSwitch`
- `Middag\Framework\Logging\Enum\LogLevel`
- `Middag\Framework\Logging\ErrorLogFallbackLogger`
- `Middag\Framework\Logging\FailSafeLogger`
- `Middag\Framework\Logging\Formatter\MiddagLineFormatter`
- `Middag\Framework\Logging\Handler\RotatingStreamHandler`
- `Middag\Framework\Logging\LoggerFactory`
- `Middag\Framework\Logging\LogTrace`
- `Middag\Framework\Logging\NullActorResolver`
- `Middag\Framework\Logging\NullOriginResolver`
- `Middag\Framework\Logging\Processor\ActorOriginProcessor`
- `Middag\Framework\Logging\Processor\RedactionProcessor`
- `Middag\Framework\Logging\Processor\TraceProcessor`
- `Middag\Framework\Logging\RedactingLogger`
- `Middag\Framework\Logging\Redactor\DefaultSecretRedactor`
- `Middag\Framework\Logging\TraceLogger`

### Mail

- `Middag\Framework\Mail\Conformance\MailTransportConformanceTestCase`
- `Middag\Framework\Mail\MailDestination`
- `Middag\Framework\Mail\MailerFactory`
- `Middag\Framework\Mail\RefusedRecipientsException`
- `Middag\Framework\Mail\Transport\AbstractHostTransport`
- `Middag\Framework\Mail\UnsendableEmailException`

### Observability

- `Middag\Framework\Observability\Contract\ErrorReporterInterface`
- `Middag\Framework\Observability\Contract\ProfileCollectorInterface`
- `Middag\Framework\Observability\ErrorReports`
- `Middag\Framework\Observability\NullErrorReporter`
- `Middag\Framework\Observability\ProfileCollector`
- `Middag\Framework\Observability\RequestId`
- `Middag\Framework\Observability\SentryErrorReporter`

### Persistence

- `Middag\Framework\Persistence\Attribute\EntityType`
- `Middag\Framework\Persistence\Collection`
- `Middag\Framework\Persistence\CollectionNormalizer`
- `Middag\Framework\Persistence\Contract\CastsAttributes`
- `Middag\Framework\Persistence\Contract\ConditionCompilerInterface`
- `Middag\Framework\Persistence\Contract\ConnectionResolverInterface`
- `Middag\Framework\Persistence\Contract\EntityInterface`
- `Middag\Framework\Persistence\Contract\EntityTypeInterface`
- `Middag\Framework\Persistence\Contract\EntityTypeRegistryInterface`
- `Middag\Framework\Persistence\Contract\MapperInterface`
- `Middag\Framework\Persistence\Contract\QueryBuilderInterface`
- `Middag\Framework\Persistence\Contract\RepositoryInterface`
- `Middag\Framework\Persistence\Contract\ResultInterface`
- `Middag\Framework\Persistence\Entity\DefaultEntityType`
- `Middag\Framework\Persistence\Entity\EntityTypeRegistry`
- `Middag\Framework\Persistence\Event\CancellableModelEvent`
- `Middag\Framework\Persistence\Event\Created`
- `Middag\Framework\Persistence\Event\Creating`
- `Middag\Framework\Persistence\Event\Deleted`
- `Middag\Framework\Persistence\Event\Deleting`
- `Middag\Framework\Persistence\Event\ModelEvent`
- `Middag\Framework\Persistence\Event\Retrieved`
- `Middag\Framework\Persistence\Event\Saved`
- `Middag\Framework\Persistence\Event\Saving`
- `Middag\Framework\Persistence\Event\Updated`
- `Middag\Framework\Persistence\Event\Updating`
- `Middag\Framework\Persistence\Loader\EntityTypeRegistrar`
- `Middag\Framework\Persistence\Mapper\AbstractMapper`
- `Middag\Framework\Persistence\Model`
- `Middag\Framework\Persistence\ModelQuery`
- `Middag\Framework\Persistence\OwnsModelSlot`
- `Middag\Framework\Persistence\Query\Expression`
- `Middag\Framework\Persistence\Query\ListOrder`
- `Middag\Framework\Persistence\Query\ListReader`
- `Middag\Framework\Persistence\Query\Page`
- `Middag\Framework\Persistence\Query\QueryBuilder`
- `Middag\Framework\Persistence\Query\RelationRef`
- `Middag\Framework\Persistence\Relation\BelongsTo`
- `Middag\Framework\Persistence\Relation\BelongsToMany`
- `Middag\Framework\Persistence\Relation\HasMany`
- `Middag\Framework\Persistence\Relation\HasOne`
- `Middag\Framework\Persistence\Relation\Relation`
- `Middag\Framework\Persistence\Repository\AbstractRepository`
- `Middag\Framework\Persistence\Scope\Scope`
- `Middag\Framework\Persistence\Scope\ScopedBy`
- `Middag\Framework\Persistence\SingleConnectionResolver`
- `Middag\Framework\Persistence\WriteResult`

### Privacy

- `Middag\Framework\Privacy\Conformance\PersonalDataPlaceConformanceTestCase`
- `Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface`
- `Middag\Framework\Privacy\Contract\PersonalMessageInterface`
- `Middag\Framework\Privacy\Contract\ResumablePlaceInterface`
- `Middag\Framework\Privacy\Contract\StoredMessagesInterface`
- `Middag\Framework\Privacy\ErasurePart`
- `Middag\Framework\Privacy\ErasureResult`
- `Middag\Framework\Privacy\ExportPart`
- `Middag\Framework\Privacy\ExportResult`
- `Middag\Framework\Privacy\PersonalData`
- `Middag\Framework\Privacy\PlaceErasure`
- `Middag\Framework\Privacy\PlaceFailedException`
- `Middag\Framework\Privacy\StoredMessage`
- `Middag\Framework\Privacy\StoredMessageKept`
- `Middag\Framework\Privacy\StoredMessageState`
- `Middag\Framework\Privacy\StoredMessagesPlace`

### Runtime

- `Middag\Framework\Runtime\NoAuthenticator`
- `Middag\Framework\Runtime\RateLimitPolicy`
- `Middag\Framework\Runtime\ScheduleOptions`
- `Middag\Framework\Runtime\SecurityHeaders`
- `Middag\Framework\Runtime\SessionCookieOptions`
- `Middag\Framework\Runtime\StandaloneApp`

### Security

- `Middag\Framework\Security\Contract\SignatureVerifierInterface`
- `Middag\Framework\Security\Enum\SignatureEncoding`
- `Middag\Framework\Security\HmacSignatureVerifier`
- `Middag\Framework\Security\UnicodePasswordHasher`

### Shared

- `Middag\Framework\Shared\Attribute\TrustedOutput`
- `Middag\Framework\Shared\Contract\DtoInterface`
- `Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface`
- `Middag\Framework\Shared\Date\IsoDateParser`
- `Middag\Framework\Shared\Date\UtcInputTimeZoneProvider`
- `Middag\Framework\Shared\Dto\AbstractDto`
- `Middag\Framework\Shared\Dto\SyncResult`
- `Middag\Framework\Shared\Enum\DebugMode`
- `Middag\Framework\Shared\Enum\Operator`
- `Middag\Framework\Shared\Util\Arr`
- `Middag\Framework\Shared\Util\Debug`
- `Middag\Framework\Shared\Util\Environment`
- `Middag\Framework\Shared\Util\Inflector`
- `Middag\Framework\Shared\Util\Typing`
- `Middag\Framework\Shared\ValueObject\Uuid`

`Uuid` is stricter than `Symfony\Component\Uid\Uuid::isValid()` on purpose:
it takes the canonical RFC 4122 form only, with the version nibble in `1-8`
and the RFC 4122 `10xx` variant nibble, matched case-insensitively and
anchored so a trailing newline is refused. That rejects the two special values
Symfony accepts, the nil UUID (`00000000-0000-0000-0000-000000000000`) and the
max UUID (all `f`): neither identifies anything, so neither is an identifier
here. A value Symfony would call valid can therefore be refused by this VO.

### Translation

- `Middag\Framework\Translation\CatalogueComparison`
- `Middag\Framework\Translation\CatalogueTranslationProbe`
- `Middag\Framework\Translation\Conformance\TranslatorConformanceTestCase`
- `Middag\Framework\Translation\MessageWithDefault`
- `Middag\Framework\Translation\Resolver\ViolationKeyMap`
- `Middag\Framework\Translation\StandaloneTranslator`
- `Middag\Framework\Translation\TranslationProbeInterface`

`ViolationKeyMap` is a private service of the container under its class name.
Its constructor takes the error-code table
(`array $codeRefinements = ViolationKeyMap::DEFAULT_CODE_REFINEMENTS`, the
public constant of the default table); a host binds its own instance under the
id, or an alias of it, to change the keys.
`AbstractFormRequest::useValidator()` takes the key map after the validator. The other changes are in
[Consumer breaks in `2.0.0`](#consumer-breaks-in-200).

The translation port is Symfony's `Symfony\Contracts\Translation\TranslatorInterface`.
`TranslationProbeInterface::has()` answers whether the catalogue holds the id;
`ValidationErrorSerializer` asks it before using a translation and falls back
to the default message of a `MessageWithDefault` otherwise.

## Host-neutral bridge contracts

These contracts are the host-neutral seams that downstream code binds
to. They follow the same versioning rules as the rest of the `@api` surface.

| Contract | Role |
|---|---|
| `Middag\Framework\Kernel\Contract\HostComponentContextInterface` | Neutral runtime context a host exposes to the adapters (component name, asset version, base path); the bridge between adapters, received by injection. `HostContext` is only a slot where the bootstrap may also store it, and no library reads that slot. |
| `Middag\Framework\Kernel\Contract\HostEventBridgeInterface` | Public OSS seam for synchronous, in-process broadcast of named host events. Adapters implement it over the host's native eventing. |
| `Middag\Framework\Kernel\Contract\ComponentNameResolverInterface` | Resolves the native component identifier (Moodle frankenstyle / WordPress plugin slug) that owns the running boot cycle. Host port: the Moodle and WordPress adapters implement it. |

### Ports without an open-source implementation

Every port either has an open-source default in this package or is needed only by a host that provides it. These ports have no default here; the table says who fulfils each one.

| Port | Fulfilled by |
|---|---|
| `Kernel\Contract\BootstrapInterface` | The consumer; the Moodle and WordPress adapters and the standalone demo ship one each |
| `Kernel\Contract\HostKernelInterface` | The Moodle and WordPress adapters |
| `Kernel\Contract\ServiceLoaderInterface` | The proprietary core and every host that discovers its own services. No production implementation ships here: a host's layout decides what a service is. The contract is proved in the open by `Kernel\Conformance\ServiceLoaderConformanceTestCase` against the reference loader `Tests\Conformance\Fixture\DiscoveryServiceLoader`, which registers through this package's own `Kernel\ServiceDiscovery` |
| `Kernel\Contract\FacadeLoaderInterface` | The Moodle and WordPress adapters |
| `Kernel\Contract\LoaderFailurePolicyInterface` | The proprietary core and every host with a distribution tier. No production implementation ships here: which failure is isolated is the host's policy. The contract is proved in the open by `Kernel\Conformance\LoaderFailurePolicyConformanceTestCase` against the reference policy `Tests\Conformance\Fixture\SlugLoaderFailurePolicy` |
| `Kernel\Contract\FailedModuleRegistryInterface` | The Moodle adapter (`middag-io/moodle`: `Runtime\Kernel` is the failed-module registry, through `registerFailedModule()` and `failedModules`), the proprietary core and the standalone demo |
| `Kernel\Contract\ComponentNameResolverInterface` | The Moodle and WordPress adapters |
| `Kernel\Contract\HostEventBridgeInterface` | The Moodle and WordPress adapters |
| `Database\Contract\TransactionManagerInterface` | The Moodle and WordPress adapters, and the standalone composition over its own connection |
| `Persistence\Contract\ConditionCompilerInterface` | The Moodle and WordPress adapters |

## Experimental types

None (FW-024, amendment of 2026-12-06): every decided type is `@api` or `@internal`, and the conformance kit classes are `@api`.

Every host port has two independent implementations, each with a named test in the implementing package (FW-024). `ModuleLoaderInterface`, `ServiceLoaderInterface` and `LoaderFailurePolicyInterface` are `@api` with the proprietary core as their host implementation; the framework ships `ModuleLoader`, and for the other two it ships no production implementation but a conformance kit class each, run in CI against an open-source reference implementation of the test suite (`DiscoveryServiceLoader` over `Kernel\ServiceDiscovery`, and `SlugLoaderFailurePolicy`). The core's host implementations extend the same kits in its private suite.

## Ports

A port is a contract the framework calls, or whose result a host hands to the framework, and a host implements. This is the one place that says which class a contract is in, and `tests/Tooling/PortMatrixTest.php` keeps it complete: every interface under a `Contract` namespace and every Symfony contract a conformance kit covers is in the table.

| Class | Rule | Promise |
|---|---|---|
| A | Common ports. The standalone default and both adapters implement the same contract. | `@api`, full promise. A conformance test is required. |
| B | Host-side ports with no standalone default by nature, implemented by at least two independent parties. | `@api`, full promise, label "host port". |
| C | Services the standalone provides. The host already solves the matter and may override. | `@api`, full promise. |
| D | Concepts both adapters have and the framework has no port for. | `@api` of the adapter that owns it, label "host-specific". No portability promise. |
| E | Asymmetric between hosts, or one implementation and no second compatible user. | `@api`, full promise; the contract states only what every host shares. |
| - | Not a host port: a contract the framework's own types implement or consume. | `@api` or `@internal` by its own tag. |

| Contract | Class | Promise | Standalone default |
|---|---|---|---|
| `Middag\Framework\Bus\Contract\UserContextResolverInterface` | A | `@api`, full promise | `Bus\NullUserContextResolver`, `Http\Auth\SessionUserContextResolver` |
| `Middag\Framework\Bus\Contract\RecurringTurnInterface` | A | `@api`, full promise | `Bus\Schedule\ScheduleTurns`, with the `schedule` option of `StandaloneApp` |
| `Middag\Framework\Bus\Contract\RecurringTurnStoreInterface` | A | `@api`, full promise | the state of the `schedule` option of `StandaloneApp`; a container with no store does not keep the turn of a queued run |
| `Middag\Framework\Database\Contract\ConnectionAdapterInterface` | A | `@api`, full promise | `Database\PdoConnectionAdapter` |
| `Middag\Framework\Database\Contract\SqlDialectInterface` | A | `@api`, full promise | chosen by the PDO driver of `PdoConnectionAdapter` |
| `Middag\Framework\Database\Contract\VersionTrackerInterface` | A | `@api`, full promise | `Database\Schema\MysqlVersionTracker` |
| `Middag\Framework\Filesystem\Contract\FilesystemInterface` | A | `@api`, full promise | `Filesystem\LocalFilesystem` |
| `Middag\Framework\Http\Contract\AuthenticatorInterface` | A | `@api`, full promise | `Http\Auth\SessionAuthenticator`, passed in by the composition |
| `Middag\Framework\Http\Contract\CapabilityCheckerInterface` | A | `@api`, full promise | `Http\Auth\SessionCapabilityChecker`, passed in by the composition |
| `Middag\Framework\Http\Contract\ResponseEmitterInterface` | A | `@api`, full promise | `Http\SapiResponseEmitter` |
| `Middag\Framework\Http\Security\CsrfTokenVerifierInterface` | A | `@api`, full promise | `Http\Security\SymfonyCsrfTokenVerifier`, passed in by the composition |
| `Middag\Framework\Privacy\Contract\StoredMessagesInterface` | A | `@api`, full promise | the messages of the `doctrine://` transports; proven through `Privacy\StoredMessagesPlace` by `PersonalDataPlaceConformanceTestCase` |
| `Middag\Framework\Kernel\Contract\BootstrapInterface` | A | `@api`, full promise | none: the consumer ships one (`BootstrapConformanceTestCase`) |
| `Middag\Framework\Kernel\Contract\ConfigResolverInterface` | A | `@api`, full promise | `Kernel\Bootstrap\EnvConfigResolver` |
| `Middag\Framework\Kernel\Contract\HookfileLoaderInterface` | A | `@api`, full promise | `Kernel\Loader\HookfileLoader` (abstract: the host supplies discovery) |
| `Middag\Framework\Kernel\Contract\HostComponentContextInterface` | A | `@api`, full promise | none: the composition root injects one (`HostComponentContextConformanceTestCase`) |
| `Middag\Framework\Kernel\Contract\MaintenanceGateInterface` | A | `@api`, full promise | `Kernel\Bootstrap\NullMaintenanceGate` |
| `Middag\Framework\Translation\TranslationProbeInterface` | A | `@api`, full promise | `Translation\StandaloneTranslator::probe()` |
| `Symfony\Component\Cache\Adapter\AdapterInterface` | A | `@api`, full promise | filesystem adapter built by `Cache\CacheBindings` |
| `Symfony\Component\Mailer\Transport\TransportInterface` | A | `@api`, full promise | `null://null` through `Mail\MailerFactory` |
| `Symfony\Contracts\HttpClient\HttpClientInterface` | A | `@api`, full promise | `Http\Client\GuardedHttpClient` (guarded decorator), inside `Http\Client\RequestIdHttpClient` |
| `Symfony\Contracts\Translation\TranslatorInterface` | A | `@api`, full promise | `Translation\StandaloneTranslator` |
| `Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface` | B | `@api`, host port | none (host port) |
| `Middag\Framework\Database\Contract\TransactionManagerInterface` | A | `@api`, full promise | `Database\Internal\DbalTransactionManager`, bound when the application has a database and brings no connection of its own |
| `Middag\Framework\Http\Security\Contract\HostLoginPolicyInterface` | B | `@api`, host port | none: without a bound policy the access gate keeps its own login and target path (host port) |
| `Middag\Framework\Http\Session\HostSessionStorage` | B | `@api`, host port | none: the standalone uses Symfony native storage (host port) |
| `Middag\Framework\Kernel\Contract\FacadeLoaderInterface` | B | `@api`, host port | none (host port) |
| `Middag\Framework\Kernel\Contract\HostEventBridgeInterface` | B | `@api`, host port | none (host port) |
| `Middag\Framework\Kernel\Contract\ComponentNameResolverInterface` | B | `@api`, host port | none (host port) |
| `Middag\Framework\Kernel\Contract\HostKernelInterface` | B | `@api`, host port | none (host port) |
| `Middag\Framework\Persistence\Contract\ConditionCompilerInterface` | B | `@api`, host port | none (host port) |
| `Middag\Framework\Bus\Schedule\RecurringCommandCatalog` | C | `@api`, full promise | the catalog built by the recurring-command pass |
| `Middag\Framework\Logging\Contract\ActorResolverInterface` | C | `@api`, full promise | `Logging\NullActorResolver` |
| `Middag\Framework\Logging\Contract\OriginResolverInterface` | C | `@api`, full promise | `Logging\NullOriginResolver` |
| `Middag\Framework\Logging\Contract\SecretRedactorInterface` | C | `@api`, full promise | `Logging\Redactor\DefaultSecretRedactor` |
| `Middag\Framework\Observability\Contract\ErrorReporterInterface` | C | `@api`, full promise | `Observability\NullErrorReporter` |
| `Middag\Framework\Observability\Contract\ProfileCollectorInterface` | C | `@api`, full promise | `Observability\ProfileCollector` |
| `Middag\Framework\Security\Contract\SignatureVerifierInterface` | C | `@api`, full promise | `Security\HmacSignatureVerifier` |
| `Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface` | C | `@api`, full promise | `Shared\Date\UtcInputTimeZoneProvider` (bound by the framework defaults) |
| `Symfony\Component\PasswordHasher\PasswordHasherInterface` | C | `@api`, full promise | `Security\UnicodePasswordHasher`, over Symfony's `NativePasswordHasher` (bound by the framework defaults) |
| `Middag\Framework\Http\Contract\CapabilityDefinitionInterface` | D | `@api` of the adapter that owns it (host-specific) | none: capability definitions are the host's own (host-specific) |
| `Middag\Framework\Http\Contract\DeclaresCapabilitiesInterface` | E | `@api`, full promise | none: optional, for a `CapabilityCheckerInterface` that knows which capabilities exist |
| `Middag\Framework\Kernel\Contract\ModuleLoaderInterface` | E | `@api`, full promise; the five row keys are the required minimum and the row shape is open | `Kernel\Module\ModuleLoader` (closed list, FW-025) |
| `Middag\Framework\Kernel\Contract\ServiceLoaderInterface` | E | `@api`, full promise | none: the host ships its discovery loader (`Kernel\Conformance\ServiceLoaderConformanceTestCase`) |
| `Middag\Framework\Bus\Contract\CommandInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Bus\Contract\DeliveryTimeInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Database\Contract\ConnectionInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Database\Contract\RecordConnectionInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Form\Contract\EntitySourceInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Filesystem\Contract\OpenFileInterface` | - | `@api` or `@internal` by its own tag | not a host port: the object a `FilesystemInterface` hands out |
| `Middag\Framework\Http\Contract\CapabilitySourceInterface` | - | `@api` or `@internal` by its own tag | not a host port: a host checks its own capabilities. None: the application binds one for `Http\Auth\SessionCapabilityChecker` |
| `Middag\Framework\Http\Contract\SessionGenerationStoreInterface` | - | `@api` or `@internal` by its own tag | not a host port: a host ends the sessions of a person by its own means. `Http\Session\DatabaseSessionGenerationStore`, bound by the application, which creates its table |
| `Middag\Framework\Form\Contract\FormValidatorInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Http\Contract\ContainerAwareInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Http\Contract\ControllerInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Http\Contract\DeferrableInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Http\Contract\ExceptionRendererInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Http\Contract\FormRequestInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Http\Contract\IgnoreFirstLoadInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Http\Contract\MergeableInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Http\Contract\RequestHandlingInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Http\Contract\RouteLoaderInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Http\Contract\RouteMiddlewareInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Kernel\Contract\BootFailurePolicyInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Kernel\Contract\FacadeInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Kernel\Contract\FailedModuleRegistryInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Kernel\Contract\HookManagerInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Kernel\Contract\HookRegisterInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Kernel\Contract\LoaderFailurePolicyInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Kernel\Contract\LoaderInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Kernel\Contract\ModuleInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Persistence\Contract\CastsAttributes` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Persistence\Contract\ConnectionResolverInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Persistence\Contract\EntityInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Persistence\Contract\EntityTypeInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Persistence\Contract\EntityTypeRegistryInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Persistence\Contract\MapperInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Persistence\Contract\QueryBuilderInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Persistence\Contract\RepositoryInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Persistence\Contract\ResultInterface` | - | `@api` or `@internal` by its own tag | not a host port |
| `Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface` | - | `@api` or `@internal` by its own tag | not a host port: a module writes one for each place where it keeps data of a person (`Privacy\Conformance\PersonalDataPlaceConformanceTestCase`) |
| `Middag\Framework\Privacy\Contract\ResumablePlaceInterface` | - | `@api` or `@internal` by its own tag | not a host port: a place that reads in parts |
| `Middag\Framework\Privacy\Contract\PersonalMessageInterface` | - | `@api` or `@internal` by its own tag | not a host port: a message says by it whose data it carries |
| `Middag\Framework\Shared\Contract\DtoInterface` | - | `@api` or `@internal` by its own tag | not a host port |

The router is class D: each adapter keeps its own `RouterInterface`, and `Http\Routing\Conformance\RouterSignatureConformanceTestCase` fixes the part they share. A host adapter proves each port it implements by extending the conformance kit class of that port: see [Writing a host adapter](docs/host-adapter.md).

## Validation errors on the wire

The framework produces validation errors in the `middag-io/ui` shapes
(`FieldMessage`, `FormErrors`, `FormErrorBags`):

- `FormValidatorInterface::validate()` and `AbstractForm::errors()` map each
  field to one message or a list of messages. A message is a string or a
  structured `Middag\Ui\Form\FieldMessage` (or its serialized array). The
  default `FormValidator` emits `FieldMessage`s with the same key, domain and
  params as the request validation path.
- `Http\Session\FlashedErrors` has one writer and one reader for validation
  errors, and it is not the Symfony flash bag:
  `flash(FormErrors $errors, ?string $bag = null)` and
  `pull(): FormErrors|FormErrorBags`. The errors are kept, serialized, in one
  session attribute that the read deletes. Errors queued under a bag name
  (the `X-Inertia-Error-Bag` header) read back as a `FormErrorBags` with that
  one bag; otherwise as a `FormErrors`. Nothing queued, or a value that is not
  the envelope, reads as an empty `FormErrors`.
- `FlashShareListener` shares what `pull()` returns as the `errors`
  prop, which matches the ui `SharedProps` `errors` slot in both cases.
- The 422 body is the error envelope plus the field map:
  `{success: false, error: 'validation_failed', message, errors}`, and each
  field is keyed as below: the `middag-io/ui` shape, not Symfony's
  `violations` list. It is what a client gets unless it asks for something
  else: a request whose `Accept` lists `application/problem+json` gets RFC
  9457 with a `violations` array instead, and a browser request with a session
  gets a 303 with the errors flashed rather than a body at all. The three
  answers to one failed validation are set out in
  [Error responses](#error-responses).
- In the 422 body and in the flashed errors, a structured message is
  `{message, key, domain, params?}`; `params` is omitted when empty and is a
  JSON object when present. Param names have no delimiters (`limit`, `count`,
  not `{{ limit }}` or `%count%`), and the posted `value` is never among them:
  the message is already resolved on the server, and a posted password must not
  reach a flash message or a 422 body.
- A field error is keyed by the snake_case name the client sent. A nested or
  indexed path is written in dot notation, segment by segment: a violation on
  `[tags][1]` or `items[0].streetName` is keyed `tags.1` or
  `items.0.street_name`.

## Request input and forms

The decisions and their tests are in
`docs/decisions/FW-019-argument-resolution-and-input.md`.

- **DTOs** map through Symfony's `#[MapRequestPayload]`, `#[MapQueryString]`
  and `#[MapUploadedFile]`; the body and the query string stay apart. A
  `?string` from a form keeps `''`, and `?int`, `?float` and
  `?DateTimeImmutable` from `''` are `null`. An out-of-format or impossible
  calendar date is a field error.
- **Dates** follow one input rule, a deliberate exception to Symfony (whose
  date normalizer falls through to PHP's `new DateTime()` parser and reads
  `next monday` or `11/12/2026`). Accepted: ISO 8601 `YYYY-MM-DD`, and
  `YYYY-MM-DDTHH:MM` with optional seconds, an optional fraction of a second
  and an optional `Z` or `±HH:MM` (upper-case `T` and `Z`). Refused with a 422
  field error: relative text (`tomorrow`, `+1 day`), slash formats, a year that
  is not four digits, an impossible date or time, and a number in the body.
  A date-time without an offset whose time a daylight saving change skips in
  the input time zone (`2026-03-08T02:30` in `America/New_York`) is an
  impossible time and is refused, not moved forward; a time that happens twice
  is the first of the two. A calendar date is never refused for that: where
  00:00 is skipped, it is the first instant of that day.
  - A **request DTO** is machine-to-machine: a date-time without an offset is
    refused; with one, the instant is kept. This applies to a date property
    without `#[Field]`. A `datetime_timezone` in the context does not change
    how the value is read; the instant read is then expressed in that zone
    (same instant, that zone's offset). The `@N` timestamp of a route argument
    (`DateTimeValueResolver`) is unchanged.
  - A **form** a person fills in: a date-time without an offset is read in the
    input time zone; one with an offset is that instant. This covers the form
    engine (the React client included) and a DTO date property declared with
    `#[Field]` that `#[MapRequestPayload]` or `#[MapQueryString]` maps: the
    property is a form field, so it is human input whatever the content type
    of the request (JSON or a form post). `2026-12-11T10:00` with
    `America/Sao_Paulo` bound is 13:00Z through the form engine and through
    the `#[Field]` DTO alike. The grammar is the same as the DTO one; only the
    missing offset is treated differently. `IsoDateParser::parseFormInput()`
    gives the instant of a posted value, and `parseApiInput()` that of a
    machine DTO value.
  - Two exceptions keep another parser, on purpose:
    1. A DTO date property with an explicit `#[Context]` that declares a
       `datetime_format` keeps Symfony's parsing of that format (with or
       without `#[Field]`). A value without an offset is read in the input time
       zone, unless the context sets `datetime_timezone`; an impossible
       calendar date is still refused.
    2. The `min_date` and `max_date` bounds a developer writes on a form field
       keep PHP's date parser for a value outside the ISO grammar (`'today'`,
       `'+1 week'`), read in the input time zone: they are configuration, not
       input. An ISO bound is read as a posted value is.
  - A **calendar date** (`YYYY-MM-DD`) has no time zone; where an instant is
    needed it is 00:00 in the input time zone.
  - The **date of an address** that a controller receives as an argument
    (`DateTimeInterface $at`) is read by Symfony's resolver, with or without
    `#[MapDateTime]`. A value without an offset is read in the input time zone,
    and not in the one of the server. A date or a time that does not exist
    (`2026-02-30`) is a 404, and is not moved to another day.
  - The **input time zone** comes only from the bound
    `Shared\Contract\InputTimeZoneProviderInterface`, UTC by default
    (`UtcInputTimeZoneProvider`). The plugin or the adapter binds it at that
    one point (the Moodle adapter can offer the user's time zone, the
    WordPress adapter the site's); no header, query parameter or field of the
    request changes it.
  - Output stays RFC 3339 with an offset.
- **`AbstractFormRequest`** works like Laravel's `FormRequest`: query and body
  are merged and the body wins; values are trimmed and then `''` becomes
  `null`, in nested arrays too (`password`, `current_password`,
  `password_confirmation` and the paths of `$trimExcept` are not trimmed);
  uploaded files are not input; a malformed JSON body is a `JsonException`
  (400). `validated()` returns only declared fields, and of a nested
  `Assert\Collection` only its keys; under a `When` or an `AtLeastOneOf` only
  the branch that ran (the alternative that passed) contributes keys.
  Differences from Laravel: the rules are Symfony constraints, access is
  `#[Auth]`, and files stay outside the input. A failure answers as every
  other validation failure does, which is the post-redirect-get loop Laravel
  also runs: a browser request that has a session and does not expect JSON
  gets the errors flashed and a **303 back to the `Referer`**, under the
  same-origin rule of `redirectBack()` (an Inertia form reads them as
  `useForm().errors`); every other client gets the 422 envelope with the
  `errors` map, and a client that asks for problem details gets RFC 9457. See
  [Controller base](#controller-base) and
  [Error responses](#error-responses).
- **Validation** uses one `ValidatorInterface` from the container, for forms,
  form requests and DTOs; a host replaces it by binding its own. On a property of
  an object, its `NotBlank` also refuses a text made only of spaces, and does not
  change the text. The properties named as a password that a form request does
  not trim are left out, and so is a constraint with a `normalizer` of its own.
- **Forms** enforce on the server: a posted value of a read-only field is
  discarded; an empty file; file `maxSize` and `accept`, by the content and
  refusing a name of another kind of file; number `min`, `max` and `step`; date
  `min`, `max` and `step` (server only: `middag-io/ui` does carry date hints —
  `min`, `max` and `step` on a `date` or `datetime` component, checked by its
  `DateHintGuard` — but this form engine never emits the `min_date` and
  `max_date` bounds as hints, so they are enforced on the server and nowhere
  else); text length; and `pattern`, sent without delimiters and anchored by
  the server as `/(*UTF)^(?:…)$/D`: UTF-8 comes from the `(*UTF)` verb, not the
  `/u` modifier (which would make `\d`, `\w`, `\s` and `\b` Unicode-aware, where
  a JavaScript `RegExp` keeps them ASCII), and `D` keeps `$` from matching
  before a trailing newline. The pattern is read as ECMAScript under the `v`
  flag, as the browser reads an HTML `pattern`. A pattern the server cannot
  reproduce is refused with an `InvalidArgumentException` when the field is
  defined (`TextField::pattern()`), and the message names the construct that
  failed. The refusals are: PCRE-only syntax (inline flags and any `(?` group
  other than `(?:`, `(?=`, `(?!`, `(?<=`, `(?<!` and `(?<name>`; the `(*VERB)`
  syntax; possessive quantifiers; `\A`, `\z`, `\Q`, `\E` and any other letter or
  digit escape that is not an ECMAScript escape); a legacy octal escape (`\01`),
  `\c` without a letter, `\x` without two hex digits, `\u` without four hex
  digits, a lone surrogate, a code point past `U+10FFFF`; a Unicode property
  that PCRE does not define alike; an unmatched `)`, an unclosed `(` or `[`; a
  quantifier on nothing, on a quantifier, an assertion or a lookaround; a `{`
  that is not `{n}`, `{n,}` or `{n,m}`; an unescaped `}` or `]`; an identity
  escape of a non-syntax character; in a class, an unescaped `( ) [ ] { } / | -`,
  a doubled punctuator, a range end that is not a single character, `\B`, and
  the class-set syntax with no translation (nested classes, `&&`, `--`,
  `\q{}`); and a back reference to a group that does not exist, inside a class,
  or to a group inside a repeated group (`(a)*\1`: ECMAScript clears the
  capture on every iteration, PCRE keeps it). A checkbox or switch absent from
  the input is `false`.
- **The option that was chosen is checked again.** A `select`, native select,
  `multiselect`, `radio`, `autocomplete` or `entity_picker` accepts only what may
  be chosen, with Symfony's `Choice`:
  - a field that names a source (`source()`) asks it, through
    `EntitySourceInterface::choosable()`, with the scope that the form declared
    (`scope()`);
  - any other accepts what is in its list, static (`options()`) or loaded
    (`optionsFrom()`, which runs again to validate the submission);
  - a field with no registered source and no list accepts no value, unless it
    carries an `Assert\Choice` rule of its own, alone or inside another
    constraint, which is then its list;
  - a field of a DTO whose property is a backed enum accepts the values of its
    cases, and its rules receive the case. A `Choice` that only the object can
    read (a `callback` naming a method that is not static) is checked on the
    hydrated object, and not by the form.
  A value that may not be chosen any more is refused also when the record
  already holds it. A picker tells its source what the record holds with
  `saved()`, so that the source can still give its name. A value of another
  scope gets the same message as one that does not exist. `tags` are typed by
  the person and are not checked.
- **A required checkbox or switch must be checked.** `required` puts
  Symfony's `NotBlank` on the field, and `NotBlank` refuses `false`, so a
  required checkbox is the "you must accept the terms" field, never "send
  true or false". A checkbox or switch absent from the input is `false`, so
  leaving it out of the post is the same as refusing it. A field that may be
  either way must not be `required`.
- **Every text and every list has a limit**: 10,000 characters and 1,000 items,
  when the field says no other. The limit of the field wins, also a larger one:
  `max()` and `maxItems()`, or an `Assert\Length` or `Assert\Count` with a `max`.
  Characters are counted, not bytes, and a line break is one, also when the browser sends
  it as two: a `textarea` and a rich text arrive in `validated()` with `\n`. For tags and other lists `max()` is the limit
  of each text. A value over the limit is reported alone, and no source of options
  is asked about it. A password keeps the limit of its type, 4096 bytes. The
  default limits are not sent to the client.
  The same limits hold for a DTO of `#[MapRequestPayload]` or `#[MapQueryString]`
  and for what a form request declares: each text, each list and each map, also
  one inside another, inside an object or as the whole body. The name of a key of
  a map is a text too. There, `Assert\Length` or `Assert\Count` with a `max` is
  how a property says another limit, also inside `All`, `Collection` or a
  compound, and `max: PHP_INT_MAX` says none. The error is under the path of the
  value, such as `tags.3`, one answer has at most 50 of these, and the other
  constraints do not run on that value, nor on the object as a whole. A smaller
  `max` is a rule as any other; the default limit goes on behind it, for when its
  group or its condition does not run. What an object of a class of PHP keeps
  (`ArrayObject`) is not read. The body of
  `#[MapRequestPayload(type: ...)]` with more than 1,000 objects needs a DTO with
  the list in a property, which says its own limit. An object that the application
  gives to the validator by itself has only the limits that it says.
  The size of the whole body has no limit here: it is of the application and of the
  server (`post_max_size`, and the one of the web server).
- **A field the schema does not declare is dropped, not refused**, unless the
  form asks. The form engine validates the schema's fields and returns only
  those, so an extra key in the post is ignored in silence. This is Symfony Form
  with `allow_extra_fields` left at its permissive reading, not at the default
  `false` that raises `ExtraFieldsException`. A form that overrides
  `AbstractForm::refusesUnknownFields()` to return `true` has an error
  (`validation.unknown_field`) under the name of each extra key. What the page
  sends for itself is not counted: `id`, `submit`, `cancel`, `save` and every
  name that begins with an underscore. A DTO mapped with
  `#[MapRequestPayload]` drops what its class does not declare, unless the
  attribute has `serializationContext: ['allow_extra_attributes' => false]`:
  then each extra key is an error of the 422, with the same
  `validation.unknown_field`, under its name (`address.planet` for one inside
  another object).
- **Invalid JSON is a 400 on any route**, never a 422 and never an empty
  payload. A body that cannot be read and says that it is neither a form nor JSON
  is a 415, by every way of reading: an `AbstractController`, a form, an
  `AbstractFormRequest`, `RequestPayload` and `#[MapRequestPayload]`. A form that PHP
  refused for its size (`post_max_size`) is a 413, before the CSRF token is asked,
  since PHP gives no field of it. PHP does not refuse JSON for its size: the
  body arrives whole (measured with PHP-FPM and Apache, in PHP 8.5.14 and 8.6.1). Only the
  built-in server of PHP 8.6, which is for development, refuses any body by itself. What the
  web server refuses never gets to the application, and has the answer of the
  server. A body that is not valid JSON raises a `JsonException`, which is a
  `RequestExceptionInterface`, and the kernel answers `400 Bad Request` with
  the envelope: through `#[MapRequestPayload]` and `#[MapQueryString]`,
  through `AbstractFormRequest`, and through a controller that reads the
  payload itself. The parse failure is reported before any constraint runs,
  so a malformed body never produces field errors, and the message stays
  `Bad Request` so the body is not echoed back (see
  [Error responses](#error-responses)).
- **Routing:** a routed controller must be a registered service tagged
  `controller.service_arguments`: add `#[AsController]`, implement
  `ControllerInterface`, let service discovery find its `#[Route]`, or define
  it in the service configuration. The route loader registers nothing and
  refuses any other class with a `LogicException` that names it.

### Input for a host adapter's own argument resolver

A host adapter that maps a request DTO with its own value resolver reads the
input and builds the DTO with the same two pieces the framework uses, and
`2.0.0` promises exactly these two:

1. **`RequestPayload::extract()`.** `extract(Request $request, array
   $trimExcept = RequestPayload::DEFAULT_TRIM_EXCEPT): array` returns the
   input of an `AbstractFormRequest`: query and body merged with the body
   winning, every string trimmed (except the keys of `$trimExcept`, matched
   by full dotted path with `*` as a wildcard) and then `''` turned into
   `null`, nested arrays included. A malformed JSON body, or one that decodes
   to a scalar, is a `JsonException` (400). `DEFAULT_TRIM_EXCEPT` is
   Laravel's list (`current_password`, `password`, `password_confirmation`).
   The other public methods of the class, `merged()` and `trim()`, are
   `@internal`.
2. **The service id `middag.request_serializer`.** Its contract is Symfony's
   `SerializerInterface`, `DenormalizerInterface` and `DecoderInterface`
   (reading input only; what `normalize()` and `encode()` produce is not
   promised). It reads `#[SerializedName]` first and then converts camelCase
   to snake_case, reads the `#[Context]` of a property, decodes JSON and
   honours `COLLECT_DENORMALIZATION_ERRORS`; the path of each collected
   error is the DTO's property name (`seatCount`), not the wire key. A date
   follows the request DTO rule above, in the bound
   `InputTimeZoneProviderInterface`, unless the call context or the
   property's `#[Context]` has a `datetime_format` key: any value of that key,
   `null` included, selects Symfony's parser instead.
   - `HttpKernelFactory::register()` registers the id, unless the builder
     already has `http_kernel` (the call is then a no-op) or an
     `argument_resolver` of the host's own (the host then registers the
     serializer itself or binds the id).
   - The service is private: take it by injection, a `Reference` to the id,
     not by `$container->get()`. A host may decorate it.
   - The class that registers it, `RequestSerializerDefinitions`, stays
     `@internal`, and so do `SerializerFactory` and the list and order of the
     normalizers.

The contract tests are in `tests/Http/RequestInputContractTest.php`.

## Persistence

The decisions and their tests are in
`docs/decisions/FW-013-repository-persistence-boundary.md` and
`docs/decisions/FW-017-database-abstraction.md`.

- **`QueryBuilder` is mutable**, like Laravel's query builder: a fluent call
  changes the builder and returns it. Branch a shared base with `clone()`.
  `get`, `first`, `count`, `exists`, `paginate`, `chunk`, `lazy`, `cursor` and
  the aggregates leave the builder unchanged.
- **Model events** use Laravel's names (`retrieved`, `creating`, `created`,
  `updating`, `updated`, `saving`, `saved`, `deleting`, `deleted`); an `-ing`
  event can be cancelled. `saveQuietly()` and `withoutEvents()` fire nothing,
  and mass updates and deletes fire no event. There is no after-commit event.
- **Scopes:** global and local, as in Laravel. Saving or deleting an instance
  that was read under a global scope does not reach a row that the scope now
  hides: it throws `MiddagNotFoundException`. A row that left the scope by its
  own change is still written, and an instance read with
  `withoutGlobalScopes()` is written with none. `fresh()` and `refresh()` read
  under the scopes: a hidden row is `null`, or `MiddagNotFoundException`.
- **Casts** implement Laravel's `CastsAttributes`; the native casts are `int`,
  `float`, `bool`, `string`, `array`, `json`, `datetime`,
  `immutable_datetime`, `date`, `timestamp` and backed enums. An instant is
  written and read in UTC, whatever the zone of the server, and a `date` is
  never converted.
- **`Persistence\Collection`** is returned by `all()`, `get()` and to-many
  relations; methods with Laravel's names behave like Laravel's. A model
  serializes the same in `toArray()`, JSON, `jsonResponse()` and an Inertia
  prop, with `$hidden` and `$visible` applied to every loaded relation.
- **Process state:** a plugin's base Model keeps its connection, casts,
  event dispatcher, global scopes, listeners and mute counter in its own slot
  (`OwnsModelSlot`); setting a slot that is already occupied replaces it and
  logs a warning. The container sets the slot's dispatcher before modules boot.
- **Engines** proven in CI: SQLite, MySQL 8.4, MariaDB 11.8 and PostgreSQL 17.

### Persistence contract changes for host adapters in 2.0.0

What changed in 2.0.0, against the pre-release line that host adapters
first targeted, in the five persistence
contracts that a host adapter implements. The framework keeps no alias and no
fallback for the old form.

- **`Database\Contract\SqlDialectInterface`** gains a required method,
  `quoteIdentifier(string $segment): string`. Every implementer must add it.
  It quotes one identifier segment, never a dotted path: double quotes with a
  `"` doubled for ANSI, SQLite and PostgreSQL, backticks with a backtick
  doubled for MySQL and MariaDB. An adapter whose host API owns the quoting
  (Moodle DML, `$wpdb`) may return the segment unchanged. The query layer
  validates every name against a closed grammar first, then quotes each
  segment through this method. `upsertClause()` now writes each column
  through `quoteIdentifier()`; the bundled dialects throw
  `InvalidArgumentException` for a column that is not a bare
  `[A-Za-z_][A-Za-z0-9_]*` name, and an implementer should do the same.
- **`Database\Contract\TransactionManagerInterface`** stays `@api`, as a
  port of every host. `executeAtomic()` and `executeGraceful()` are unchanged, and
  `afterCommit()` is a new required method: a work runs after the outermost
  commit, or never when its part was undone. An implementer uses
  `Database\AfterCommitQueue` and extends the kit
  `Database\Conformance\TransactionManagerConformanceTestCase`. It tells the queue
  how each boundary ended: `commit()`, `rollback()`, or `endUnknown()` when nobody
  knows, because the server ended the transaction or the commit had no answer. Then no work
  of that boundary runs, the log says so, and the cache is still cleared, also when
  the boundary around is undone. The nesting rule is the same on
  every host: the first failure ends the whole transaction, also when the code
  caught it. Inside an open boundary a failure rethrows the same Throwable, and
  the outermost call saves nothing and throws that first failure. The kit checks
  it. `ConnectionInterface::transaction()` follows the same rule, also in a
  `PdoConnectionAdapter` built by hand. Only the
  outermost `executeGraceful()` returns the Throwable, after the rollback. An operation must not return a Throwable. The Moodle and
  WordPress adapters implement it.
- **`Database\Contract\ConnectionAdapterInterface`**: no signature change.
  Through `RecordConnectionInterface` it now states that the table and every
  record or condition key are untrusted: an adapter that writes them into
  SQL text checks that each key is a bare column name first, as
  `PdoConnectionAdapter` does, and never quotes its way around a bad one.
  `Database\Enum\Capability` stays open: `supports()` answers `false` for a
  case the adapter does not know.
  `execute()` returns the number of rows affected as reported by the driver:
  0 means no row matched or changed, DDL returns 0, and MySQL-family drivers
  report changed rows, not matched rows, as Doctrine DBAL does, unless the connection enables found rows (CLIENT_FOUND_ROWS / PDO::MYSQL_ATTR_FOUND_ROWS). The count is a
  contract, so a guarded `UPDATE ... WHERE ... IS NULL` that returns 1 then 0
  works as a claim. The conformance kit asserts it, inside and outside
  `transaction()`. An adapter whose host does not expose the count cannot pass
  the kit.
  An e-mail or a call to another system does not leave inside a transaction of the
  library: the `TransportInterface` of the mail and the `HttpClientInterface` of the
  container throw `Database\OutsideInTransactionException`, whose code is
  `outside_in_transaction`. It is not a `TransportExceptionInterface`, and a worker
  does not try the message again. `afterCommit()` and a message for a queue in the same
  database are the two ways, and only the second where the host or the application opened
  the transaction around it. Inside a call of the library nothing leaves, whoever opened the transaction
  around it; one that the host or the application opened, with no such call, does not
  count. There is no option to turn it off. It holds in every container that binds
  `AfterCommitQueue`, as the standalone composition with a database, Moodle and
  WordPress do.
  The message of a `MiddagPersistenceException` is fixed text, such as
  `SQL execute failed.`, and is not the text of the database. Its cause is a
  `PDOException` with the SQLSTATE, `errorInfo` and, when the sentence of the server
  is one that the library knows, the names of the table, the column or the key; the
  values of the row are not in it.
- **`Persistence\Contract\ConditionCompilerInterface`**: unchanged.
- **`Persistence\Contract\EntityInterface`**: unchanged.

The mutable `QueryBuilder` (a fluent call changes the builder; branch with
`clone()`) and `Persistence\Collection` (returned by `all()`, `get()` and
to-many relations) change no signature of these five contracts: none of them
takes or returns a query builder or a collection. They change code that calls
the query builder, not the adapter that implements the contracts.

## SQL identifiers

The query layer binds every value as a parameter. Identifiers cannot be
bound, so the framework checks each one against an allowlist before it
builds any SQL, and throws an `InvalidArgumentException` for anything else:

- A name is `[A-Za-z_][A-Za-z0-9_]*`. A table is `table` or `schema.table`; a
  column is up to three names joined by dots (`table.column`). An alias is
  one name. Surrounding whitespace, quotes, backticks, comments, parentheses
  and statement separators are rejected.
- `QueryBuilder` checks the table it is built for, every column a `where*()`,
  `whereColumn()`, `groupBy()`, `update()`, `upsert()`, `sum()`, `avg()`,
  `min()`, `max()`, `value()`, `pluck()` and `find()` take, every record key
  `insert()`, `insertGetId()` and `updateOrInsert()` write, and the join
  table, alias, operator (`=`, `<>`, `!=`, `<`, `<=`, `>`, `>=`) and columns.
  A select item is `*`, `table.*` or a column, the column optionally
  followed by `alias` or `AS alias`. `having()` and `orderBy()` take a
  column; the order direction is `asc` or `desc`, in any case. A join
  table may carry its alias (`'posts AS p'`); the dialect's table prefix
  applies to the name only. `upsert()` and `insert()` column names are bare
  names.
- A plain string is always checked. An aggregate or a function written as
  a string (`COUNT(*)`, `SUM(amount)`, `LOWER(name)`) is rejected; pass it
  as a `Persistence\Query\Expression`, which `select()`, `addSelect()`,
  `orderBy()`, `orderByDesc()`, `groupBy()`, the left side of `having()` and
  `orHaving()` and the left side of `where()` and `orWhere()` accept (and
  `ModelQuery` and `Model::where()` pass through). An `Expression` is written
  into the SQL verbatim, with no check and no quoting; the value compared
  against it is still bound. Never build an `Expression` from user input.
  `count()`, `sum()`, `avg()`, `min()` and `max()` build their own aggregate
  over a checked column.
- `Model::save()` and `AbstractRepository::save()` insert through the query
  builder, so the table and every attribute or record key are checked before
  the record reaches `RecordConnectionInterface::insert()`, whatever the
  adapter. Their updates and deletes already go through the builder.
- `PdoConnectionAdapter`'s record helpers (`insert()`, `update()`,
  `delete()`, `find()`, `findAll()`) check the table and require every
  record or condition key to be a bare name. An adapter that implements
  `RecordConnectionInterface` and writes record or condition keys into SQL
  must check them the same way: a caller may pass keys it did not choose. `StandardSqlDialect`, `PostgresSqlDialect` and
  `MysqlSqlDialect` check, then quote, the column names given to `upsertClause()`.
- Identifiers are validated and then quoted. Every checked name is written
  through `SqlDialectInterface::quoteIdentifier()`, one dotted segment at a
  time: double quotes in `StandardSqlDialect` and `PostgresSqlDialect`
  (a `"` doubled), backticks in `MysqlSqlDialect` (a backtick doubled).
  `*` stays bare (`table.*` quotes the table only). A column or table named
  after a reserved word (`order`, `group`, `user`) therefore works as a plain
  string, and a mixed-case name (`createdAt`) means that exact name on
  PostgreSQL. A host adapter whose own API owns the quoting (Moodle, WordPress)
  may return the segment unchanged. `quoteIdentifier()` is a required method
  of `SqlDialectInterface` from 2.0.0: an external dialect must add it.
- An identifier outside the allowlist is a programming error: the
  `InvalidArgumentException` is not mapped to a client status, so through
  the HTTP kernel it answers 500. A column that comes from input (a sort or
  filter parameter) must be checked by the application against its own
  allowlist before it reaches the query builder.
- The raw-SQL methods (`ConnectionInterface::execute()`, `fetch()`,
  `fetchAll()`, `RecordConnectionInterface::cursor()`) run the SQL they are
  given unchanged. Never build that SQL, or an identifier passed to the query
  builder, from user input: map a user's choice (a sort column, say) onto a
  fixed list of identifiers first.

## Model mass assignment

`Model` follows Eloquent's mass-assignment rules for the constructor,
`fill()`, `create()`, `firstOrNew()`, `firstOrCreate()` and
`updateOrCreate()`:

- `$guarded` defaults to `['*']`: mass assignment on a model that declares
  neither `$fillable` nor `$guarded` throws a `LogicException` naming the key,
  as Eloquent's `MassAssignmentException` does. `setAttribute()`, property
  writes and rows hydrated from the database are not mass assignment.
- A key listed in `$fillable` is always assigned, even when `$guarded` lists
  it. With `$fillable` declared, any other key is dropped.
- A `$guarded` list blocks its keys, compared case-insensitively. With
  `$guarded = []` and no `$fillable`, every key is assigned except one that
  holds a dot or starts with an underscore.
- Otherwise a dropped key is skipped silently. A key that is assigned but is not a bare
  column name still never reaches the insert: `save()` checks every
  attribute key (see [SQL identifiers](#sql-identifiers)) and throws an
  `InvalidArgumentException` first.
- `isFillable()` and `isGuarded()` answer for one key.
- `$hidden` lists attributes that `toArray()` and `jsonSerialize()` leave
  out, so they stay out of `json_encode()` and of Inertia props. Inertia
  serializes a model through `jsonSerialize()` whether it is a prop itself,
  an item of a `Page` from `paginate()` (normalized as its list of items) or
  a property of a DTO: any `JsonSerializable` object nested in a prop goes
  through its own `jsonSerialize()` before the getter-based object
  normalizer is tried. A hidden attribute is still
  readable through `getAttribute()` and still persisted. `getHidden()`
  returns the list.

## HTTP kernel

The HTTP kernel is Symfony's `HttpKernel` (the `http_kernel` service). The
framework registers it with `HttpKernelFactory::register()`, which
`KernelPasses::register()` calls once; there is no kernel class of the
framework's own. A host enters at the Symfony `HttpKernelInterface`: it builds
one `Request` at its entry point, calls `handle()`, hands the response to a
`ResponseEmitterInterface` and calls `terminate()`. [Request lifecycle](docs/request-lifecycle.md)
lists the events in order and where each piece of the framework runs.

- **Symfony core.** `RouterListener` (with the framework's
  `RedirectingUrlMatcher`), `ErrorListener` (status and log only, it renders
  nothing), `ResponseListener`, `LocaleListener` (the route's `_locale` reaches
  `Request::setLocale()`) and, on 7.4, `CacheAttributeListener`, or
  `ControllerAttributesListener` on 8.x. The kernel is built with
  `handleAllThrowables`, so a PHP `Error` in a controller is a 500.
- **Optional PSR-15 edge.** `Psr15RequestHandler` adapts the Symfony kernel to a
  PSR-15 `RequestHandlerInterface`: it converts the PSR-7 request in and the
  response out, calls `handle()` as a main request that catches, and never calls
  `terminate()`. The kernel itself does not need PSR-7, and no class of the
  framework wraps it for the standalone target: whoever embeds the kernel calls
  Symfony's `HttpKernel`, `SapiResponseEmitter` and `terminate()` itself, until
  the standalone composition exists.
- **Own listeners.** Plain classes under `Http\EventListener`, each declared
  with `#[AsEventListener]`, which is the single source of the event, the method
  and the priority (the Event map of the kernel record lists them). The public
  ones are `CorsListener`, `RouteAccessListener`, `RouteMiddlewareListener`,
  `ControllerLifecycleListener`, `ControllerResultListener` and
  `InertiaResponseListener`. The ones that give the request its id, mark the
  debug flag and turn an exception into an answer are `@internal`.
  The session, flash, CSRF and cache-control listeners are in
  [Session](#session) and [CSRF](#csrf).
  `RefuseController` is how a `kernel.controller` listener refuses a request.
- **Extension point for an adapter.** A host adapter registers its own
  listeners and subscribers with the tags of the event dispatcher and its own
  value resolvers with the tag `controller.argument_value_resolver` (a priority
  orders them). A `kernel.controller` listener at priority 64 or above is
  refused at compile time: that range belongs to the framework's gate and route
  middleware, and an adapter's platform check runs below it, after the gate has
  accepted. The adapter does not reimplement the order of the gate.
- **Value resolvers.** The `argument_resolver` is Symfony's `ArgumentResolver`.
  The framework adds its own, with the priorities of the argument record: for a
  form (`FormValueResolver`, the public one), for a form request, for a class
  tagged `middag.inertia_entry`, for the values of the route, and the one that
  explains why a closure cannot receive a service. A controller is a service tagged `controller.service_arguments`
  (a class that implements `ControllerInterface`, or carries `#[AsController]` or
  `#[Route]`, is tagged for you), and an action gets a service through
  Symfony's `ServiceValueResolver`. A facade swap reaches an action argument
  through the decorator `FacadeSwapPass` puts on the accessor; there is no
  resolver of the framework's own for it.
- **`#[Map*]`.** A DTO argument is built by Symfony's `#[MapRequestPayload]`,
  `#[MapQueryString]` and `#[MapUploadedFile]`, with the framework's request
  serializer; a failed validation is the framework's 422. See
  [Route arguments](#route-arguments).
- **Two-phase route middleware.** `RouteMiddlewareInterface` has `before(Request):
  ?Response` and `after(Request, Response): Response`; there is no
  `process($request, $next)`. `before()` runs on `kernel.controller` after the
  gate and before the arguments are resolved, outermost first, and the first
  `Response` refuses the request. `after()` runs on `kernel.response`, innermost
  first, on error responses too, and the outer middleware get it on a refusal. A
  middleware is a service found through the locator
  `middag.route_middleware_locator` (a class that implements the interface is
  tagged for you); an id that is not a class, does not implement the interface or
  is not a registered service fails when the routes load.
- **Emitter.** `ResponseEmitterInterface::emit(Response)`; `SapiResponseEmitter`
  is the default: it calls `Response::send()`, which writes the status line and the
  headers and then the content through `sendContent()`, so a `StreamedResponse`
  or a `BinaryFileResponse` streams chunk by chunk.
- **Request.** No class under `src/` builds a request from the PHP globals. The
  request is the one the kernel dispatched, taken from the request stack; the
  composition entry point is the one place that reads the globals.

## Standalone composition

`Middag\Framework\Runtime\StandaloneApp` (`@api`, `final`, FW-025) is the one standalone composition. An application that runs without Moodle or WordPress builds it with one call and gets the container, the HTTP kernel, the console and the listeners in a fixed order. The framework has no `StandaloneRuntime` and no `ServiceMap`: the bus, the database connection and the worker are services of the composition, and the worker is `messenger:consume`.

```php
StandaloneApp::create(
    projectDir: dirname(__DIR__),            // absolute; holds src/, composer.json, optional config/services.php, var/
    environment: 'prod',                     // or said by APP_ENV; nobody saying it is refused
    authenticator: SessionAuthenticator::class, // an instance, a class, or NoAuthenticator::None written out
    trustedHosts: ['^app\.example\.com$'], // required when debug is false
)->run(Request::createFromGlobals());
```

**Options.** Typed named parameters of `create()`, and nothing else: no options array, no builder, no setter, so an unknown option is a PHP `Error` at the call. The list is fixed by a reflection test (`tests/Runtime/StandaloneCompositionTest`); adding an option is a change of FW-025.

| Option | Default | Rule |
|---|---|---|
| `projectDir` | required | Absolute, existing directory with `src/` and a `composer.json` that maps it (PSR-4). |
| `debug` | `false` | Whether an error shows its details; `true` in production fails. |
| `authenticator` | required | An `AuthenticatorInterface` instance; the class-string of a concrete one (`SessionAuthenticator::class`), registered as a private, autowired service with the composition's session and CSRF token storage; or `NoAuthenticator::None`. Any other string fails. |
| `accessDefault` | `RequireLogin` | `RequireLogin` with an authenticator, `Public` with `NoAuthenticator::None`; any other pair fails. |
| `environment` | what `MIDDAG_ENV` or `APP_ENV` says | `dev`, `test`, `prod` or an alias; nobody saying it fails, an unknown name in the option or in a variable fails, and so does a `MIDDAG_ENV`, `APP_ENV` or `PHPUNIT_TEST` signal that names another environment. |
| `cookie` | `new SessionCookieOptions()` | Session cookie name (null, the default, is `<application id>_session`), lifetime, path, domain, `secure` (null follows the request), `sameSite`. Always `HttpOnly`; `none` needs `secure: true`; `secure: false` only with debug. |
| `flashBag` | `new FlashBag()` | `new AutoExpireFlashBag()` for one-request messages. |
| `trustedProxies`, `trustedHeaders` | none, Symfony's header set | IPs, CIDR ranges or `PRIVATE_SUBNETS`; `*`, `**`, `REMOTE_ADDR`, `0.0.0.0/0` and `::/0` fail. |
| `trustedHosts` | none | Host regexes; required when `debug` is false. |
| `renderer`, `logger` | framework defaults | The logger is always wrapped in `RedactingLogger`, and each record gets the field `_trace` (`TraceLogger`), with who acted when a person did; the default is Monolog on the PHP error log. |
| `modules` | `[]` | Closed list of `AbstractModule` classes (`ModuleLoader`). |
| `transports`, `failureTransport` | sync | Name to Messenger DSN; a durable transport needs a failure transport; `in-memory://` fails in `prod`; so does `sync://` as the failure transport of a queue; `doctrine://` needs `databaseUrl`. |
| `delivery` | `[]` | Message class to `Delivery`: what happens with a lost delivery and the total time, for a type that the application cannot annotate. |
| `scheduleTimezone` | `UTC` | The time zone of a schedule that names none; a name that does not exist fails. |
| `schedule` | none | `ScheduleOptions(LockFactory, CacheInterface)`: where the schedules keep their turn and their state. Without it, `messenger:consume scheduler_<name>` is refused with a message that says what to pass; nothing else changes. |
| `databaseUrl` | none | DBAL URL of the one connection; the framework's `ConnectionAdapterInterface` wraps its native PDO. |
| `mailerDsn` | `null://null` | Symfony Mailer DSN. |
| `mailSafeAddress` | none | Out of production, the one address that receives every e-mail; without it nothing is sent there, with a warning in the log. No effect in production. |
| `cors` | none | Global CORS response headers for a route without `#[Cors]`; never answers a preflight. |
| `rateLimit` | `new RateLimitPolicy()` (120 per minute per client IP) | `null` turns it off. |
| `securityHeaders` | `new SecurityHeaders()` | `frame-ancestors` list, `Referrer-Policy`, HSTS max age, and the redirect of a request in clear to https, which is on in production. |
| `inertia` | none | The Inertia settings; without them the Inertia request listener is not registered. |
| `storageDirectory` | `<projectDir>/var/storage` | Absolute root of the default filesystem; a relative path fails. |
| `sessionLifetime` | `43200` (12 hours) | Seconds from the login to the end of a session of `SessionAuthenticator`, even in use, checked on the server; below 1 fails. |
| `version` | none | The version of the application, written in each line of the log; without it the line says `unknown`. |
| `failurePolicy` | stop the start | A `BootFailurePolicyInterface`: what happens when a module fails in `register()` or `boot()`. |

Every wrong option is told in one error. An empty value counts as one not given.

**Fixed order.** No step is replaceable. Higher priority runs first.

| Event | Priority | Listener |
|---|---|---|
| `kernel.request` | 1024 | the id of the request begins |
| `kernel.request` | 384 | `InertiaRequestListener`, the settings (only with `inertia`) |
| `kernel.request` | 256 | Symfony `ValidateRequestListener` (an untrusted `Host` is a 400) |
| `kernel.request` | 252 | `RateLimitListener` (429 with `Retry-After`) |
| `kernel.request` | 251 | `InertiaRequestListener`, the shared props of the providers (only with `inertia`) |
| `kernel.request` | 250 | `CorsListener::onRequest` (preflight of a route with `#[Cors]`) |
| `kernel.request` | 128 | `RequestSessionListener` |
| `kernel.request` | 120 | `FlashShareListener` |
| `kernel.request` | 32 | Symfony `RouterListener` |
| `kernel.controller` | 128 | `RouteAccessListener`: login, capability, then CSRF |
| `kernel.controller` | 118 | `CsrfTokenShareListener` |
| `kernel.controller` | 64 | route middleware |
| `kernel.response` | 1024, -256 | `X-Request-Id` in the answer |
| `kernel.response` | -15 | `CorsListener::onResponse` |
| `kernel.response` | -100 | `XsrfCookieListener` |
| `kernel.response` | -200 | `SecurityHeadersListener`: `nosniff`, `frame-ancestors`, `X-Frame-Options`, `Referrer-Policy`, HSTS on a secure request outside debug; never overwrites a header |
| `kernel.response` | -1000, -1001 | session cache control, session save |
| `kernel.terminate` | -1024 | the services with state are reset |
| `kernel.terminate` | -2048 | the id of the request ends |

Session, then flash, then CSRF holds by construction, with or without an authenticator: the composition always owns a session, so an unsafe method without a valid token is a 403 `csrf_token_mismatch` (`StandaloneApp::csrfEnabled()`).

**One discovery point.** `ServiceDiscovery` runs over `src/` and over the directory of each listed module outside `src/`. Routes come from the controller services it registers (`#[Route]` is autoconfigured), through `RouteLoader`; nothing scans a route directory. Module hooks are the hook register services (tagged `middag.hook_register`) that the module lists in its `HOOKS` constant; a register listed by two enabled modules is refused. CORS has one implementation, the kernel's `CorsListener`; the `cors` option only supplies its global policy. The `EntityTypeRegistryInterface` is filled at compile time from the discovered classes: a class with `#[EntityType]` is registered as a `DefaultEntityType` with the attribute's key and label, and a service that implements `EntityTypeInterface` is registered as it is, with no configurator and no `EntityTypeRegistrar` call. A model class marked with Symfony's `#[Exclude]` is not a service but is still registered from its `#[EntityType]`, and its reflection is tracked, so the cached container is rebuilt when the class changes. A model in a directory discovery excludes (`Entity`, `Dto`, `Domain/Model`, or an `exclude` glob over a directory), an abstract class, or a class that `#[When]`/`#[WhenNot]` leave out of the current `kernel.environment` is not registered; a single file excluded by name still registers from `#[Exclude]` with `#[EntityType]`. Two `#[EntityType]` classes with the same key fail the compile with a message that names both.

**Modules.** `ModuleLoader` validates the closed list (a class that exists, is concrete and extends `AbstractModule`; no duplicate; every dependency listed; no cycle), orders it by dependencies (ties keep the list order), and for each enabled module registers `getContainerExtension()`, loads it with no configuration and calls `build()` on the same builder. `register()` and `boot()` run after the compile; a module that fails to boot stops the application. A pass that tags services for a framework pass uses a priority from 11 to 99.

**Infrastructure.** The only `HttpClientInterface` is the guarded stack of `HttpClientFactory::create()` (no private networks); the mailer runs on `mailerDsn`; `cache.app` is a `FilesystemAdapter` in `<projectDir>/var/cache/<environment>/pools/app`, with a namespace seeded by the project directory, and an `ArrayAdapter` in `test`. The rate limiter counts in its own filesystem pool in every environment. `Symfony\Component\Routing\Generator\UrlGeneratorInterface` is Symfony's `UrlGenerator` over the compiled `RouteCollection` and the `RequestContext` that `RouterListener` fills from the current request, so `AbstractController::generateUrl()` and `redirectToRoute()` work. The console (`console()`) reads Symfony's Messenger and Scheduler commands (`messenger:consume`, `messenger:failed:*`, `messenger:setup-transports`, `messenger:stats`, `messenger:stop-workers`, `debug:scheduler`) and every `#[AsCommand]` service through the container command loader.

**Maintenance.** With the `maintenance` option, off by default, the gate the application gives stands the application down: every route answers 503 with `Retry-After`, after the access gate, and `messenger:consume` finishes the message it has and takes no other; one started during the maintenance waits and exits with 0 when it ends. The other commands go on. `maintenanceCapability` names the capability of who still uses the application, signed in, and the login path of the authenticator stays open. A gate that cannot answer counts as under maintenance. `Kernel\Bootstrap\FileMaintenanceGate` is the gate over a file, with the commands `maintenance:on` (reason and declared end) and `maintenance:off`; a maintenance past its end goes on until it is lifted. A host adapter keeps its own gate and does not change.

**Ports.** The composition binds the standalone default of the ports the matrix ("Ports") gives one, each only when the project or a module has not bound it: `ConfigResolverInterface` to `EnvConfigResolver`, `MaintenanceGateInterface` to `NullMaintenanceGate`, `FilesystemInterface` to `LocalFilesystem` rooted at the `storageDirectory` option (default `<projectDir>/var/storage`), and `SignatureVerifierInterface` to `HmacSignatureVerifier` (SHA-256, hex, on the container's clock). `HookManagerInterface` is bound to `HookManager` by `FrameworkDefaults` for every host (FW-007), so the standalone and the adapters get it without a binding of their own; it is the accessor of `HookFacade`. A port without a standalone default, `HostComponentContextInterface` (the composition root injects it, FW-015), `EntitySourceRegistry` and `CapabilitySourceInterface`, is left unbound: when a service that stays in the container needs it, the compile fails with `The standalone composition has no default <port>, <what needs it>. Bind <port> in config/services.php or in a module, or disable the service that needs it.`; when nothing needs it, nothing fails. A controller action argument typed on such a port fails the same way when the action is resolved.

**Project configuration wins.** The composition registers its replaceable defaults after discovery and the project's `config/services.php`, and only for an id the project has not defined, as an application's configuration wins over a bundle's in Symfony: `cache.app`, `Psr\Log\LoggerInterface`, `HttpClientInterface`, the mailer `TransportInterface`, the DBAL `Connection`, `ConnectionAdapterInterface` and `UrlGeneratorInterface`. A `LoggerInterface` the project defines becomes the inner logger, still wrapped in `RedactingLogger`; defining it in `config/services.php` and passing the `logger` option fails with a `LogicException`. The listeners of the fixed order are not replaceable this way.

**Dump.** The compiled container is dumped under `<projectDir>/var/cache/<environment>/container/<key>`, where the key hashes every option except the object options set as synthetic services: `authenticator`, `renderer`, `logger`, `inertia` and `flashBag` (of the first four, only whether one was given). The database URL, the mailer DSN and the transport DSNs enter the key only through the hash and reach the container only through another synthetic service set on every boot, `StandaloneSecrets`, never as a parameter or a definition argument, so the dumped files hold none of them. A transport DSN that references an environment variable or a parameter stays a reference the container resolves, as in Symfony: the reference alone (`%env(MESSENGER_DSN)%`) or after a literal scheme (`redis://%env(REDIS)%`). Literal text beside a reference, such as `redis://user:secret@%env(HOST)%`, is refused at boot with a `LogicException` naming only the scheme. The dump holds an environment reference, never its value; the value of a parameter is part of the container and is written into the dump, as in FrameworkBundle, so a secret goes in an environment variable. The guarantee covers the DSN only: the values of `TransportOptions::$options` are definition arguments and are dumped, so a credential goes in the DSN or in an environment variable, never in the options. A literal `%` of a DSN, such as one of a percent-encoding, is written `%%`.

**What stays out.**

- `run()` takes the request: the entry script builds it from the PHP globals, so no class of the framework reads them.
- The composition is not a kernel to extend: extension goes through `modules` and `config/services.php`.
- No allow-list for the SSRF guard, no wildcard trusted proxy, one global rate limit (see FW-025, Deliberate exceptions).
- The console has `middag:rate-limiter:prune`, which deletes the expired entries of the rate limiter pool; an application schedules it, because a filesystem pool deletes an expired entry only when it reads it.
- `middag:log:debug <part> --minutes=30` turns on the detailed log of one part, for up to 60 minutes; `--off` turns it off. The state is in `cache.app`, so a running worker sees it within five seconds. The part `app` is the default logger of the composition, and is refused with the `logger` option, whose level is the one of that logger.

### Consumer breaks in `2.0.0`

The `@api` members that this release removes or changes, and the behaviours that
a consumer can observe. This list is not complete: what changed from one release
candidate to the next is also in the sections of the candidates in
[UPGRADING.md](UPGRADING.md#between-release-candidates-of-200). The framework
keeps no alias and no fallback for the old form.

**Removed `@api` types**

- `Runtime\StandaloneRuntime`, with `__construct()`, `pdo()`, `connection()`,
  `services()`, `logger()`, `transports()`, `bus()` and `worker()`. Use
  `StandaloneApp::create()`: the connection, the bus, the transports and the
  logger are services of its container, and the worker is `messenger:consume`.
- `Runtime\ServiceMap`, with `with()`, `get()` and `has()`. Register the
  services in the container (`config/services.php` or a module's `build()`).

**Types that are `@internal` now**

Only the library connects them. They keep their names and what they do, and the
container goes on building them. Do not use them from outside.

- `Bus\DependencyInjection\MessageRoutingPass`
- `Bus\DependencyInjection\MessengerServices`
- `Http\ArgumentResolver\FormRequestValueResolver`
- `Http\ArgumentResolver\InertiaValueResolver`
- `Http\ArgumentResolver\RouteScalarValueResolver`
- `Http\ArgumentResolver\UnresolvableClosureArgumentValueResolver`
- `Http\EventListener\DebugMarkListener`
- `Http\EventListener\ExceptionRenderListener`
- `Http\EventListener\RequestIdListener`
- `Http\EventListener\ValidationFailedListener`
- `Http\EventListener\WrappedExceptionUnwrapListener`
- `Http\Inertia\InertiaSharedPropsResetter`
- `Kernel\EventListener\HttpResetServicesListener`

The constructors of the public listeners and of `FormValueResolver` are
`@internal` too: get the object from the container, never with `new`.

**Removed `@api` methods**

- `AbstractModule::registerControllers()`, `AbstractModule::discoverClassesBySuffix()`
  and `AbstractModule::getModuleDirectory()`. A subclass that calls or
  overrides them fails. Controllers come from service discovery
  (`#[Route]` is autoconfigured), and a module adds services through
  `getContainerExtension()` or `build()`.

**Changed `@api` signatures**

- `HookRegisterInterface::register(HookManagerInterface $hooks): void` is an
  instance method (it was `public static function register(): void`). A
  register is a private, autowired service: it takes its own dependencies in
  its constructor and the hook manager as the argument, so it needs no facade.
  `AbstractHookRegister::registerActions()` and `registerFilters()` are
  instance methods that receive the hook manager. An implementation with the
  static signature is a fatal error.
- `AbstractModule::registerHooks()` runs only the registers the module lists
  in the new `protected const HOOKS` (`list<class-string<HookRegisterInterface>>`),
  once per boot. It no longer matches registers by namespace: a module that
  lists none runs none, so a module with hooks must list them. A listed class
  that is not a `middag.hook_register` service, or a container that binds no
  `HookManagerInterface`, throws `LogicException`. The standalone composition
  binds `HookManager` when the project does not, and `HookManagerInterface` is
  a host entry (public) in every container `KernelPasses::register()` builds.

- `StandaloneApp::create()`: `$authenticator` is
  `AuthenticatorInterface|class-string<AuthenticatorInterface>|NoAuthenticator`
  (native `AuthenticatorInterface|string|NoAuthenticator`). A class is
  registered as a private, autowired service aliased as
  `AuthenticatorInterface`, so `SessionAuthenticator::class` gets the
  composition's session and token storage. A string that is not a concrete
  authenticator class fails `create()`. Existing calls keep working.

- `AbstractFormRequest::useValidator(ValidatorInterface $validator, ViolationKeyMap $keyMap, ?TranslatorInterface $translator = null)`:
  the key map is the new second argument, and the translator moves to the
  third.
- `ViolationKeyMap` is `final readonly`, with
  `__construct(array $codeRefinements = self::DEFAULT_CODE_REFINEMENTS)`; the
  table is the public constant `DEFAULT_CODE_REFINEMENTS`. `new ViolationKeyMap()`
  keeps working.
- `InertiaConfiguration::__construct(?string $version = null, ?string $bundlePath = null, ?Closure $urlGenerator = null, ?Closure $htmlBootstrap = null, string $appId = 'app')`:
  the `$sharedProps` argument and the public `$sharedProps` property are
  removed. A call with `sharedProps:` is an `Error` (unknown named
  parameter). Each shared prop moves to a service that implements the new
  `Http\Inertia\SharedPropsProviderInterface` (`provide(Request $request): array`),
  autoconfigured with the tag `middag.inertia.shared_props`; a static value is
  a provider too. The Moodle and WordPress adapters' `registerInertia` must
  stop passing shared props in the configuration and register their shared
  props (identity and the like) as provider services of the component's
  container.
  The `htmlBootstrap` closure takes three arguments, `$page`, `$json` and
  `$request`: the JSON prepared for an HTML attribute is gone. The closure of
  `InertiaFactory::setHtmlBootstrap()` takes the first two.
- An index or a key of a schema descriptor names its columns in `fields` only.
  With `columns` there, the schema adapters and `MigrationRunner` throw
  `MiddagPersistenceException` before any table changes.
- `InertiaRequestListener::__construct(RequestStack $requestStack, ?InertiaConfiguration $configuration = null, ?Closure $afterWrite = null, iterable $sharedProps = [])`:
  the new fourth argument takes the providers. `HttpKernelFactory::register()`
  passes the tagged iterator of `middag.inertia.shared_props`; a composition
  that builds the listener itself passes its providers there.

- `Kernel\Contract\FacadeLoaderInterface` (`@api`, host port) declares
  `getDefinitions(): array` (`array<string, class-string<FacadeInterface>>`,
  the facade classes the host found, by short name). An implementation
  without the method is a fatal error; a host passes the values to
  `KernelPasses::register()`. The key is the class's unqualified name as
  declared (`ReflectionClass::getShortName()`), compared byte for byte. Two
  different facade classes with the same key are refused with a
  `LogicException` that names both, when `getDefinitions()` runs; an
  implementation never keeps one of them in silence. The same class found
  twice is not a collision.
- `Kernel\Contract\HostKernelInterface` (`@api`, host port) states its
  lifecycle: `init()` is idempotent and the adapter base keeps one instance
  per `static::class`. Whether `init()` throws on a boot failure, what
  `container()` does before `init()` and when `handle()` may be called are
  host-defined, and each adapter documents them.
- `Kernel\Contract\ModuleLoaderInterface` and
  `Kernel\Contract\ServiceLoaderInterface` are `@api`. A module row carries
  at least `class` (`class-string<ModuleInterface>`), `slug`, `group`,
  `priority` and `hidden`; the shape is open, and the framework neither reads
  nor passes on an extra key.
- The persistence contracts a host adapter implements:
  `SqlDialectInterface::quoteIdentifier(string $segment): string` is a new
  required method, and so is `TransactionManagerInterface::afterCommit()`.
  The full list is in
  [Persistence contract changes for host adapters in 2.0.0](#persistence-contract-changes-for-host-adapters-in-200).

**Changed behaviour**

- The Inertia version is `{contract}.{build}`: `ContractEnvelopeInterface::VERSION`
  of middag-io/ui, a dot, then the build part (the version given to
  `InertiaVersionManager::setVersion()`, `InertiaAdapter::version()` or
  `InertiaConfiguration::$version`, else the md5 of the bundle, else `dev`).
  `InertiaVersionManager::getVersion()`, the page's `version` and the
  `X-Inertia-Version` header carry it, so `getVersion()` no longer returns
  the value `setVersion()` was given. A test that asserts a literal version
  prefixes it with `ContractEnvelopeInterface::VERSION . '.'`. A client that
  holds a page from before the change gets the 409 and reloads once.
- `AbstractModule::boot()` no longer discovers controllers. `registerHooks()`
  runs only the hook registers the module lists in its `HOOKS` constant, read
  from the hook locator (services tagged `middag.hook_register`); a listed
  class that is not such a service fails the boot, and nothing scans the
  module directory.
- The default `DefaultExceptionRenderer` that `HttpKernelFactory::register()`
  binds takes the container's `ValidationErrorSerializer` and `ViolationKeyMap`.
  The `violations` titles of a 422 built from a Symfony `ValidationFailedException`
  use the host's key map and translator, as the validation listener does.
- An occupied facade slot logs its warning in the logger of the new container
  and in that of the previous one.
- With `ContainerFactory::build(..., ?string $facadeBase)` given, a facade on
  the default slot that reaches the compile (`HookFacade` without a subclass
  included) is a `LogicException`.

- `FrameworkDefaults::register()` binds `Observability\NullErrorReporter` to
  `ErrorReporterInterface` and `Bus\NullUserContextResolver` to
  `UserContextResolverInterface` when the container has no binding, so a
  service that autowires either port resolves without a host binding, and
  `has()` on either id answers `true`. A host binding replaces the default.
- The default `RendererRegistry` is fed by the tag `middag.form_renderer`
  (`RendererRegistry::TAG`). `InertiaRenderer` carries it at priority 100; a
  renderer service a host tags joins the registry, and a host that binds its
  own `RendererRegistry` keeps it.
- `ErrorLogFallbackLogger`'s default channel is `app` (it was a framework
  name). A log reader that matched the old channel must match `app`.
- A standalone composition without the `inertia` option registers no
  Inertia listener and no Inertia resetter. An `InertiaResponse` that reaches
  `ControllerResultListener` throws a `LogicException` and is never encoded
  as JSON.
- In the `test` environment, every container `KernelPasses::register()`
  builds has one more public id, `test.service_container`
  (`TestServiceContainerPass::ID`). In `dev` and `prod` it does not exist,
  and a module cannot register the pass (see [Test-services locator](#test-services-locator)).
- The standalone console has the command `middag:rate-limiter:prune`.
- Break of this release candidate: the case `Database\Enum\Capability::AffectedRows`
  (added in an earlier 2.0.0 release candidate) is removed. The affected-row
  count of `ConnectionInterface::execute()` and of the query builder's
  `update()`, `delete()` and `upsert()` is a contract for every adapter, so
  there is nothing to gate on. Code that named the case is a fatal error;
  delete the check. `QueryBuilder::updateOrInsert()` decides by `exists()` on
  the attributes: existing rows are updated and a missing one inserted, and it
  returns `true` in both cases. The update's count never decides the result,
  so a row that already holds the values is a success on MySQL-family drivers
  too. The update is limited to one row, as Laravel's, where the connection
  supports `Capability::UpdateLimit` (MySQL and MariaDB); elsewhere it updates
  every row that matches the attributes. It returns `true` for an identical
  row (Laravel returns the update's result, `false` there on MySQL-family
  drivers).
- `Database\Enum\Capability::UpdateLimit`: the engine accepts a limit on an
  `UPDATE`. `PdoConnectionAdapter` claims it on the `mysql` driver, and the
  query builder's `update()` honours a `limit()` only on a connection that
  claims it: on PostgreSQL and SQLite, `update()` after `limit(n)` ignores
  the limit and updates every matching row. The case is new in an open enum: an adapter that does not know it
  answers `false`, and the connection kit checks that a claim changes one row.
  `ConnectionAdapterInterface::supports()` must be total: it ends its
  `match` with `default => false` and never throws for a case added later; the
  kit's `supportsAnswersForEveryCapabilityAndNeverOverClaims` asserts it.
- `Model::save()` on an existing model writes only the attributes that
  changed since it was read or last saved, as Eloquent does; a save with
  nothing changed runs no SQL and does not touch `updated_at`. A copy read
  before another writer changed the row no longer puts back the columns it
  never changed. New public methods: `getDirty()`, `isDirty(?string $key)`,
  `getOriginal(?string $key)` and `syncOriginal()`. A subclass that assigned
  `$attributes` directly and relied on every column being written calls
  `syncOriginal()` only after a write, or marks the column dirty by assigning
  it.
- `StandaloneApp::create(transports:)` takes, for each name, a DSN or a
  `Bus\DependencyInjection\TransportOptions`, which carries the transport
  options, the serializer, the retry strategy and a per-transport failure
  transport, as Symfony's messenger configuration does. A failure transport
  that names no transport is refused at `create()`.
- `messenger:consume` is `Bus\Console\ConsumeMessagesCommand`, Symfony's
  command with `--stop-when-empty`. `middag:recurring:run <recurring>`
  (`Bus\Console\RunRecurringCommand`) handles one `#[RecurringCommand]` now,
  in the process.
- Compile-time readers for an adapter's compiler pass:
  `Bus\DependencyInjection\MessengerTopology::fromContainer()` returns
  `list<TransportDeclaration>` in a pass before `TYPE_AFTER_REMOVING` and throws a
  `LogicException` when a transport receiver has no recorded DSN or the
  topology was already removed, and
  `RecurringCommandCatalog::declarationsFrom()` returns the declarations once
  `RecurringCommandPass` (priority 10 in `TYPE_BEFORE_OPTIMIZATION`) has run,
  and throws a `LogicException` when called before it.
  The build parameter `.middag.messenger.transports` (removed before the
  container is dumped, so a DSN never reaches `getParameter()` at runtime) and
  the arguments of the
  catalog definition are internal.
- The standalone `EntityTypePass` leaves out an interface, an enum or a trait
  that carries `#[Exclude]` and `#[EntityType]`, and refuses a class with both
  `#[When]` and `#[WhenNot]`, as Symfony refuses it on a service.
- `CsrfTokenVerifierConformanceTestCase::hostSessionIsPerEntry()` (default
  `false`) and `hostSessionStorage()`: a host whose stateless entry never
  reads the session cookie returns true, and the cookie cases prove with its
  real storage that the cookie opens no session there and leaves the verdict
  for another user's credential unchanged.
- The test-services locator leaves out hidden ids, those that start with
  `.`. FW-022 records why its semantics are those of Symfony's
  `test.private_services_locator`.
- `AccessRequirements` has no default CSRF token id: the constructor takes
  `$csrfExempt` and `$csrfTokenId`, and `undeclared()` and `optOut()` take the
  id. A caller that builds requirements by hand passes
  `AccessRequirementReader::defaultCsrfTokenId()`.
- `composer.json` declares conflict floors for the optional packages whose
  versions an `@api` type depends on: `doctrine/dbal <4.4.5`,
  `sentry/sentry <4.0 || >=6.0` and the Symfony messenger transports, `symfony/lock`
  and `symfony/expression-language` outside `^7.4 || ^8.1`.
- Break of this release candidate: in the standalone composition, two
  `#[EntityType]` classes that declare the same key fail the container
  compile; before, the last one silently replaced the first. Rename one key.
  A model class marked `#[Exclude]` that carries `#[EntityType]` is now in the
  entity type registry (before, it was missing).
- Fixed in this release candidate: on PHP 8.3, a second dumped container in
  one process with a `#[Lazy]` service no longer fails with "Cannot declare
  class ...Ghost...". No consumer change.

- Break of this release candidate: a request DTO date without a declared
  `datetime_format` is read by the date input rule (see
  [Request input and forms](#request-input-and-forms)) instead of PHP's date
  parser. `next monday` and `11/12/2026` are now a 422 on every such property.
  On a property without `#[Field]`, a date-time without an offset
  (`2026-12-11T10:00`) is a 422 too; send ISO 8601 with an offset
  (`2026-12-11T10:00-03:00` or `...Z`). A calendar date is 00:00 in the input
  time zone (UTC by default) instead of the server's time zone and the current
  time.
- Break of this release candidate: a DTO `#[Field]` date property mapped by
  `#[MapRequestPayload]` or `#[MapQueryString]` reads a date-time without an
  offset (the browser's `datetime-local` value, `2026-12-11T10:00`) in the
  input time zone, as the form engine does, instead of the server time zone.
  It is UTC unless the plugin or the adapter binds
  `InputTimeZoneProviderInterface`; a plugin whose server time zone was not
  UTC and that relied on it binds the provider. A
  `#[Context(datetime_format: ...)]` on the property keeps Symfony's parsing
  of that format, in the server time zone.
- Break of this release candidate: a `#[Context(datetime_timezone: ...)]`
  without a `datetime_format` no longer decides the time zone a DTO value
  without an offset is read in (a calendar date, and a date-time of a
  `#[Field]` property, are read in the input time zone). The zone still sets
  the offset the mapped instant is expressed in.
- Break of this release candidate: a form DATETIME field also accepts a
  fraction of a second and an offset, and a value without an offset (and the
  `min_date`/`max_date` bounds, which keep PHP's date parser for a non-ISO
  value because they are configuration) is read in the input time zone,
  which is UTC unless the plugin or the adapter binds
  `InputTimeZoneProviderInterface`.

**Additions a subclass can collide with**

- `AccessInvariantConformanceTestCase::createKernel(AccessGate $gate, callable $middleware, ValueResolverInterface $resolver): HttpKernelInterface`
  (protected). A subclass that already declares a `createKernel()` with
  another signature fails.
- `AbstractModule::getContainerExtension()`, `build()` and `getPath()`. A
  subclass that already declares one of them with another signature fails.

**Additive (no break)**

- `CorsListener`: `GLOBAL_POLICY_ID` and an optional fifth argument
  `?Cors $global = null`.
- `CacheBindings::defaultPool(?string $cacheDirectory, string $environment, string $namespace)`.
- `DefaultExceptionRenderer::__construct(?bool $debug = null, ?ValidationErrorSerializer $serializer = null, ?ViolationKeyMap $keyMap = null)`.
- `AbstractFacade::slotOf()`, `ContainerFactory::build(..., ?string $facadeBase = null)`
  and `FrameworkDefaults::register(ContainerBuilder $container, array $facadeClasses = [], bool $defaultSlot = true)`.
- New requirements: `symfony/rate-limiter` and `symfony/finder`.
- `Kernel\Container\TestServiceContainerPass` (`@api`, new) with `ID`,
  `PRIORITY` and `register(ContainerBuilder $container, string $environment): void`.
- `RendererRegistry::TAG` (`'middag.form_renderer'`).
- Raised floors: `nyholm/psr7` `^1.8.2`, `psr/http-factory` `^1.1` and
  `symfony/translation-contracts` `^3.6`. A project locked below one of them
  must update it.
- Lowered floor: `symfony/deprecation-contracts` `^2.5 || ^3.0` (it was
  `^3.5`); no project needs a change.
- `Shared\Contract\InputTimeZoneProviderInterface`, `Shared\Date\UtcInputTimeZoneProvider`
  and `Shared\Date\IsoDateParser` (`@api`, new). `FrameworkDefaults` binds
  the provider to UTC and registers the parser when the container has neither.

**Internal constructors (no promise)**

`ValidationErrorBag`, `ViolationMessages` and `FormValidator` now require the
key map or the messages. They are `@internal`; the container builds them.

## Session

The session is Symfony's `Session` (HttpFoundation), and flash is Symfony's
`FlashBag`; the framework has no session, flash or session-interface class of
its own. Code that takes a session asks for
`Symfony\Component\HttpFoundation\Session\SessionInterface`, and code that
reads flash asks for `FlashBagAwareSessionInterface`.
`HttpKernelFactory::registerSession(ContainerBuilder, SessionTarget, array $options = [])`
registers the `Session` (one instance, shared by the listeners, the CSRF token
storage and the authenticator) and the listeners below. Until the standalone
composition exists it is the only entry point for the session: a test
composition or a host calls it, and nothing else builds a session. A request
that reaches the kernel carries the session, so `$request->getSession()` works.

- **Listeners** (the order is in [Request lifecycle](docs/request-lifecycle.md)).
  `RequestSessionListener` (`kernel.request`, 128) calls `Request::setSession()`
  on the main request, unless the request already has a session, and starts
  nothing. `FlashShareListener` (`kernel.request`, 120) shares `FlashBag::all()`
  (a list of messages per level) and the flashed validation errors as Inertia
  props, only when the request has a previous session, so an anonymous request
  never opens one. `SessionCacheControlListener` (`kernel.response`, -1000) and
  `SaveSessionListener` (`kernel.response`, -1001, standalone only) are below.
- **Storage per target.** `SessionTarget::Standalone` owns the PHP session:
  `NativeSessionStorage` built from `SessionOptionsResolver`, and
  `MockArraySessionStorage` only when the environment is `test` or the option
  `mock_storage` is true. A CLI SAPI that is neither throws a `LogicException`
  that names the option, so a long-running worker never shares a session
  between users; a session already active (`session.auto_start=1`) or headers
  already sent throws too, because the hardened options would be dropped
  without a word. `SessionTarget::Host` takes the host's
  `HostSessionStorage` (the option `host_storage` names its service) and builds
  a `HostSession` over it; a host without one fails loudly.
- **Mock session cookie.** With the mock storage, `MockSessionCookieListener`
  (`@internal`) carries the session between requests as Symfony's session
  listener does for a storage that sends no cookie: on `kernel.request` (126)
  the session cookie's value becomes the id of the session, and on
  `kernel.response` (-1002, after the save) a session that holds data gets its
  cookie (`MOCKSESSID`), and the cookie of a session left empty is cleared. A
  test that replays the cookies of a response, as Symfony's test client does,
  has `hasPreviousSession()` true, so the flash and the errors of a redirect
  reach the next request (`tests/Runtime/StandaloneTestSessionTest`).
- **Cookie hardening.** `SessionOptionsResolver` states `use_strict_mode=1`,
  `use_cookies=1`, `lazy_write=1`, `cookie_httponly=1`, `cache_expire=0` and
  `cache_limiter='0'` (not the empty string: with `''` Symfony's session
  handler sends a `Cache-Control` of its own, and with `'0'` neither PHP nor
  Symfony sends one, so the listener below owns the one header). `SameSite` is
  the stricter of the ini value and `Lax`; `None` stands only with the option
  `allow_same_site_none` and `Secure`. `Secure` follows
  `Request::isSecure()`, so a trusted proxy counts, and an ini that already
  asks for it stays. A value the host's php.ini made stricter is never
  loosened. `use_only_cookies` and `use_trans_sid` are forced with `ini_set()`
  because the storage no longer accepts them as options: a session id never
  travels in a URL.
- **Cache-Control.** `SessionCacheControlListener` runs on every target. A
  main-request response that used the session, or whose request carries the
  attribute `_middag_csrf_token` (so a token that did not come from a `Session`,
  such as a Moodle sesskey or a WordPress nonce, still counts), gets
  `private, must-revalidate, max-age=0` and an `Expires` of now. A response
  that used neither is left alone. A route that wants its own header sets
  Symfony's `AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER`; the
  listener always removes that header and then does nothing.
- **Save.** `SaveSessionListener` saves a started session after every other
  response listener, so a redirect never races the next request. A host owns
  its own write and close and does not register it.
- **Flash.** `FlashBag::add()` appends, so two `add('success', ...)` give
  `['a', 'b']`, and `peek()` does not consume. `AbstractController::flash()`
  writes to the session of the current request and throws a `LogicException`
  when the request has none, as Symfony's `addFlash()` does. The option
  `flash_bag` accepts `AutoExpireFlashBag::class` for messages that live
  exactly one request, read or not; the default keeps a message until it is
  read. Validation errors are not flash messages: `FlashedErrors` keeps them
  (see [Validation errors on the wire](#validation-errors-on-the-wire)).
- **Bag keys are options.** `registerSession()` takes `attributes_key`
  (default Symfony's `_sf2_attributes`), `flash_key` (Symfony's
  `_symfony_flashes`), `errors_key` (`_middag_errors`) and `csrf_namespace`
  (`_csrf`). On a host, where plugins share the user's session, the adapter
  passes keys of the plugin (`_middag_<component>_attributes`,
  `_middag_<component>_flashes`), so one plugin never consumes another's
  flash, errors or target path; the standalone keeps Symfony's keys. The four
  are also container parameters (`middag.session.attributes_key`,
  `middag.session.flash_key`, `middag.session.errors_key`,
  `middag.session.csrf_namespace`). An empty value, or an option the method
  does not know, throws an `InvalidArgumentException`.
- **Host contract.** `HostSessionStorage` extends `SessionStorageInterface` and
  adds `hostSessionActive()`, `supportsRegenerate()` and `supportsSave()`;
  `HostSession` is the `Session` built over it. `start()` and `getBag()` throw
  `HostSessionInactiveException` once the host closed its session, so a write
  is never lost in silence. When `supportsRegenerate()` is false, `regenerate()`
  on the storage and `invalidate()` and `migrate()` on the `HostSession` throw
  `HostSessionOwnedException` before they change anything (the session id
  belongs to the host); when true they change the id and keep the data. Both
  exceptions extend `MiddagException`. When `supportsSave()` is false, `save()`
  does nothing. `Http\Session\Conformance\HostSessionStorageConformanceTestCase`
  is the kit an adapter extends.
- **The server keeps the hash of the session id.** With no host, the record of a
  session is kept under the SHA-256 of the id, over the save handler that the PHP
  configuration names (`session.save_handler`, `session.save_path`), so what is in
  the store opens no session. The storage of a host is not wrapped. Test:
  `tests/Http/Session/HashedIdSessionHandlerTest`.
- **Limit.** The native storage is the PHP request model, one request per
  process. A long-running worker builds the kernel per request or uses another
  storage; the framework does not reset the `Session` between requests.

Tests: `tests/Http/Session/RequestSessionListenerTest`,
`SessionOptionsResolverTest`, `SessionStorageFactoryTest`,
`NativeSessionWebSapiTest`, `SaveSessionListenerTest`,
`SessionCacheControlListenerTest`, `FlashBagSemanticsTest`
(`twoAddsOfALevelAreAList`), `FlashedErrorsTest`, `HostSessionTest`,
`SessionRegistrationTest`, and, over real HTTP with the built-in server,
`SymfonySessionIntegrationTest` (cookie flags, one `Cache-Control` header, a
stricter ini value kept, a planted session id not adopted).
`tests/Architecture/SessionContractRemovalTest` fails on any session type of
the framework's own.

## CSRF

CSRF protection is Symfony's `symfony/security-csrf` token manager, built
explicitly, checked inside the access gate and open to hosts through one
verification port. The framework does not use Symfony's security firewall.

- **Where it runs.** `AccessGate::decide()` checks login, then capability, then
  CSRF; the first check that fails ends the decision, so an anonymous request
  gets the login answer and never a CSRF answer. The step runs when
  `AccessGate::csrfApplies()` is true, which it is whenever an authenticator or
  a session is bound, and the route did not opt out. A composition with a
  session and no authenticator is protected too: a POST without a valid token
  is refused. A gate that has a session or an authenticator and no verifier
  refuses every unsafe method, logs at `critical`, and the boot fails for the
  pair (`AccessConfigurationPass`).
- **Refusal.** `MiddagCsrfTokenMismatchException` (a
  `MiddagAuthorizationException`) is a 403 with the code `csrf_token_mismatch`
  on every target, rendered like any other error (the envelope, problem+json,
  the host's renderer, a 403 and not a 419 for an Inertia visit).
- **Safe methods and candidates.** A request is safe only when both its method
  and its real method are GET, HEAD, OPTIONS, TRACE or QUERY, so a POST that
  carries `_method=OPTIONS` is checked. For any other request
  `AbstractCsrfTokenVerifier::isRequestValid()` accepts a valid value among the
  header `X-CSRF-Token`, the header `X-XSRF-TOKEN` and `_token` from the form or
  JSON body (a host adds its own in `candidates()`), so the `X-XSRF-TOKEN` an
  axios client sends on its own does not hide a correct `_token`.
- **Explicit manager.** `CsrfTokenVerifierFactory` builds the manager with all
  three arguments, never the constructor defaults: a 256-bit generator,
  `SessionCsrfTokenStorage` over the injected `Session` (it needs no
  `RequestStack` and opens the session with the hardened options), and a
  namespace taken from `isSecure()`, so a token made over HTTP is not valid over
  HTTPS and a trusted proxy is honoured. `SessionCsrfTokenStorage::clear()`
  removes only the keys under its namespace. `CsrfNoDefaultsTest` fails on a
  manager built with defaults or on `NativeSessionTokenStorage`.
- **Mask.** The value handed to the client is masked afresh on every call, so
  two responses carry two different strings and both validate; the stored token
  does not change and is never the value the client sees.
- **Rotation.** `SessionAuthenticator` (standalone) runs `migrate(true)` and then
  clears the token storage at login, and `invalidate()` and then clears it at
  logout, so a token read before a login is refused after it and an old session
  cookie does not authenticate after logout. A host rotates its own session and
  token.
- **Ending every session of a person.** `AuthenticatorInterface::endAllSessions()`
  ends the sessions that exist, on every machine, from their next request on;
  with `keepCurrent` the session that asks stays. `SessionAuthenticator` needs a
  `SessionGenerationStoreInterface`: the login copies the number of the person
  into the session, and a session with another number is invalidated whole. The
  number is read once per request, and when it cannot be read nobody is let in.
  With no store bound, `endAllSessions()` throws a `LogicException` and nothing
  else changes.
- **The end of a session.** With `SessionAuthenticator` a session ends a fixed
  time after the login, even in use: 12 hours, or the `sessionLifetime` option of
  `StandaloneApp`. The time of the login is in the session and the server checks
  it, so the cookie does not decide. A session past its time, or that does not
  say when it began, is invalidated whole. A host ends its own sessions.
- **Same-origin.** `RequestOriginChecker` is added to the token and never
  replaces it. `Sec-Fetch-Site` decides when present (only `same-origin` is
  accepted); otherwise a present `Origin` decides alone, as Symfony's
  `SameOriginCsrfTokenManager` does, and `Referer` is read only when there is
  no `Origin`. `Origin: null` is a mismatch. A mismatch is refused even with a
  valid token; a match or no header still needs a valid token.
- **Token on the page.** `CsrfTokenShareListener` (`kernel.controller`, 118,
  after the gate accepted the request) asks the verifier for the token of the
  route's id, shares it as the Inertia prop `csrfToken` and sets the request
  attribute `_middag_csrf_token`. It runs for every route that did not opt out,
  except for a visitor with no session on a public page of an application with
  no host: the origin of the request protects its form
  (`AccessGate::checksTheOriginAlone()`), and the page opens no session.
  `XsrfCookieListener` (`kernel.response`, -100) writes
  the `XSRF-TOKEN` cookie from that attribute: the masked value of the prop,
  readable by script (the Inertia client reads it), `Secure` when
  `isSecure()`, with the `SameSite` and `Path` of the session cookie. It sets one
  cookie per response.
- **Opt-out and token id.** `#[Csrf(disabled: true)]` opts a route out (a
  webhook, an API that authenticates by token); it counts only in the body of
  the concrete controller class or on a closure, as `#[Auth(login: false)]`
  does, so a descendant keeps its check. An opted-out route never opens the
  session through CSRF and never gets a token. `#[Csrf(id: 'delete_user')]`
  makes the route check the token of that id (the method wins over the class).
  `middag:routes:access` shows the state in a `csrf` column, and `--strict`
  lists every exempt route.
- **Host port.** `CsrfTokenVerifierInterface` (`getToken()` and
  `isRequestValid()`) is what the gate calls. A host extends
  `AbstractCsrfTokenVerifier`, implements `isTokenValid()` over its own check (the
  Moodle sesskey, the WordPress nonce) and adds its own sources to
  `candidates()`; it gets the gate, the 403 and the cookie with no code of its
  own. `SymfonyCsrfTokenVerifier` is the standalone one.
  `Http\Security\Conformance\CsrfTokenVerifierConformanceTestCase` is the kit
  an adapter extends.
- **Stateless host requests.** A request that carries no cookie session (a
  web service token) is checked by the protected hook
  `AbstractCsrfTokenVerifier::statelessRequestIsValid(Request, string): ?bool`
  (`null` by default). `isRequestValid()` stays final: after the safe-method
  and origin checks, it consults the hook only when the container gave the
  verifier a `HostSessionStorage` (`useHostSession()`, final, called by the
  wiring) and `hostSessionActive()` is false. `true` and `false` decide; `null`
  falls back to the token. Without the storage, or with the host session open,
  the hook is never consulted. With the host session closed,
  `RequestSessionListener` attaches no session and `FlashShareListener` neither
  reads nor consumes the flash.
- **Dependency.** `symfony/security-csrf` and `symfony/security-core` are in
  `require`, with the same constraint, because the default composition carries
  the guarantee.

Tests: `tests/Http/Security/CsrfMaskingTest`, `CsrfTokenVerifierFactoryTest`,
`SessionCsrfTokenStorageTest`, `CsrfTokenReaderTest`, `CsrfSameOriginTest`,
`CsrfTokenShareListenerTest`, `CsrfFailureRendersForbiddenTest`,
`AccessGateTest`, `tests/Http/Attribute/CsrfTest`,
`tests/Http/Inertia/XsrfCookieListenerTest`,
`tests/Http/Auth/SessionAuthenticatorCsrfRotationTest` and
`tests/Integration/CsrfWithoutAuthenticatorTest`.

## Security defaults

Access is decided by one function, `AccessGate::decide()`, which the listener
`RouteAccessListener` calls on `kernel.controller` at priority 128, before the
route middleware, the controller lifecycle and the resolution of the action's
arguments. It checks login, then capability, and the first check that fails ends
the decision: an anonymous caller gets "login required", never a capability
error, and then CSRF is the third check of the same function (see
[CSRF](#csrf)). `AccessRequirementReader` is the only code that reads `#[Auth]`
and `#[Csrf]`.

A host binds `Http\Security\Contract\HostLoginPolicyInterface` when its own
settings can require a login on a route the gate grants (a site that forces
login everywhere) or keep the page to return to in its own store:
`RouteAccessListener` asks `loginRequired()` on every granted request and calls
`rememberTarget(Request $request, string $localTarget)` instead of
`TargetPath::save()`, only when `TargetPath::save()` would save (a safe method,
not an XML HTTP request unless Inertia, a local path), with the validated local
path and query from `TargetPath::targetOf()`. The host stores `$localTarget`,
never a URL built from the request. Without it nothing changes.
`Http\Routing\ActionPath`, the effective path the attribute readers walk, is
public for a host that reads its own attributes.

**#1. With an authenticator bound, a route without `#[Auth]` requires login.**
`#[Auth(login: false)]` in the body of the concrete controller declares a route
public; without an authenticator a route without `#[Auth]` is public. The
`AccessDefault` (`RequireLogin` or `Public`) is derived from the authenticator
unless the composition sets the parameter `middag.access_default`, and a pair
that disagrees fails the boot. Test:
`tests/Http/Security/AccessDefaultMatrixTest::everyRowOfTheMatrixAnswersItsStatus`
(authenticator yes or no, four kinds of declaration, three callers, the status
of each row). `middag:routes:access --changed` lists the routes whose access
changes because an authenticator is bound, and `--strict` makes the exit status 1
when there is one; `--format=json` is stable for a diff in CI.

**#2. A declaration whose port is missing fails the boot, and fails closed at
runtime.** `AccessConfigurationPass` throws a `LogicException` that names the
route (when its `#[Route]` can be read), the class and the action, and the
missing port, for `#[Auth]` with no `AuthenticatorInterface` and for a
capability with no `CapabilityCheckerInterface`. A capability also fails the
boot when the checker is the `SessionCapabilityChecker` and no
`CapabilitySourceInterface` is bound. What the boot cannot see (a
closure, a gate assembled by hand) is refused at runtime: a missing
authenticator is a 401 for every client and never a redirect, a missing or
throwing checker is a 403, a throwing authenticator refuses. A checker that also
implements `DeclaresCapabilitiesInterface` says which capabilities exist: in
`dev` and in `test`, a route that requires one that is not declared stops the
start, with an error that names every such route and its key; in production only
that page is refused, with a warning in the log. Tests:
`tests/Http/DependencyInjection/UndeclaredCapabilityTest`,
`tests/Http/DependencyInjection/BootFailsOnUnverifiedAuthTest::theBootThrowsAndNamesTheRouteAndTheClass`,
`tests/Http/DependencyInjection/AccessConfigurationPassTest` and
`tests/Http/EventListener/RouteAccessListenerTest::aMissingAuthenticatorAnswers401AndNeverGrants`.

**#3. An unsafe request that carries a session is refused without a valid CSRF
token.** The CSRF step is part of the access gate and runs whenever an
authenticator or a session is bound, so a composition with a session and no
login is protected too; a route that authenticates by token opts out with
`#[Csrf(disabled: true)]`, and `middag:routes:access --strict` lists each
opt-out. The refusal is a 403 with the code `csrf_token_mismatch`, never a 419.
An overridden method (`_method=OPTIONS` on a POST) is not safe, and a token that
is valid but comes from another origin is refused. Tests:
`tests/Integration/CsrfWithoutAuthenticatorTest::aPostWithoutATokenGets403CsrfTokenMismatch`,
`tests/Http/Security/AccessGateTest::loginThenCapabilityThenCsrf`,
`tests/Http/Security/CsrfFailureRendersForbiddenTest::aJsonClientGetsTheEnvelopeWithTheCsrfCode`,
`tests/Http/Security/CsrfTokenReaderTest::anOverriddenPostIsNotSafe`,
`tests/Http/Security/CsrfSameOriginTest::aMismatchWithAValidTokenIsRefused`
and `tests/Http/Attribute/CsrfTest::disabledSkipsTheCheckAndNeverStartsTheSession`.

**#8. Cookies carry their flags.** In the standalone composition the session
cookie is `HttpOnly`, `SameSite=Lax` (a stricter php.ini value is kept) and
`Secure` over HTTPS, directly and behind a trusted proxy, and not over HTTP; a
forwarded protocol from an untrusted peer does not make it `Secure`. On every
target the `XSRF-TOKEN` cookie is `Secure` when the request is secure. Tests,
over real HTTP: `tests/Http/Session/SymfonySessionIntegrationTest::theCookieIsHttpOnlyAndLaxAndNotSecureOverHttp`,
`theCookieIsSecureWhenTlsEndsAtPhp`, `theCookieIsSecureBehindATrustedProxy`,
`aForwardedProtoFromAnUntrustedPeerDoesNotMakeItSecure` and
`aStricterIniIsNotLoosened`; and
`tests/Http/Inertia/XsrfCookieListenerTest::secureFollowsIsSecureNotTheScheme`.

**#9. Login rotates the session and the token, and logout invalidates the
session (standalone).** `SessionAuthenticator::login()` changes the session id
and clears the CSRF tokens before it stores the identity; `logout()` invalidates
the whole session and clears the tokens. The session cookie a client held before
logout does not authenticate afterwards, and a session id planted by a client is
not adopted. Tests:
`tests/Http/Auth/SessionAuthenticatorCsrfRotationTest::loginMigratesTheSessionAndClearsTheTokens`,
`logoutInvalidatesTheSessionAndClearsTheTokens`,
`anOldSessionCookieDoesNotAuthenticateAfterLogout`, and
`tests/Http/Session/SymfonySessionIntegrationTest::aPlantedSessionIdIsNotAdopted`.

**#10. The queue never deserializes an arbitrary class.** `CommandSerializer`
decodes only a class that implements `CommandInterface` and only the stamps on
its closed list (`DelayStamp`, `RedeliveryStamp`, `ErrorDetailsStamp`,
`SentToFailureTransportStamp` and the framework's own); it never calls
`unserialize()`. A row with another class or another stamp is refused. Tests:
`tests/Bus/CommandSerializerSecurityTest` and
`tests/Bus/CommandSerializerStampsTest` (FW-008, "Serialized-payload contract").

**#11. The HTTP client refuses private destinations.** The client that
`HttpClientFactory::create()` returns checks the destination of every request
and every redirect hop, pins the address it checked, and refuses a connection
to another address: loopback, private, link-local and metadata addresses are
refused, as literals, in IPv6-mapped, decimal or octal forms, or by name. The
one exception is `internalHost` on that call, which names one host, and never a
network: every other private address stays refused. A host client uses the
host's own protection through `DestinationGuardInterface`. Only an HTTPS
destination is accepted, on the first request and on a redirect, even to the
same host. An `http://` address is refused with a `TransportException` that says
what to change, and there is no option to allow it. The rule is of the
destination, so a proxy may speak plain HTTP. A host written with percent-encoding is checked, pinned and connected
to in its decoded form. With a proxy the checked address is still pinned, and a
numeric proxy host that is not a canonical IP literal is refused. A proxy passes
the guard's proxy policy before any request, an IP literal as it is and a name by
the addresses `resolveProxy()` gives for it; the default refuses a proxy at a
link-local, metadata, multicast or unspecified address, and accepts a private or
loopback one. A proxy given by name is handed to the transport as the first
address the guard accepted (scheme, credentials and port kept), so the transport
never resolves the name again; an `https://` proxy keeps its name for the
certificate check.

On a redirect to another origin (another scheme, host or port, whatever the
status), a credential does not follow. A key or a signature may be in a header of
any name, so only the headers that describe the content go on (`Accept`,
`Accept-Encoding`, `Accept-Language`, `Cache-Control`, `Content-*`, `Range`,
`Transfer-Encoding` and `User-Agent`), and the client certificate stays behind.
Within the same origin every header follows, and a 307 or 308 sends the body
again. To another origin a write does not go on: a redirect that keeps its method
ends the call, the message names both origins, and
`UnknownOutcomeException::isCauseOf($failure)` is true. The option
`extra.redirect_origins` of a call or of a client names the origins that it may go
to. A POST that gets a 301, a 302 or a 303 becomes a GET with no body, as in
Symfony, so the write does not reach the new address: configure the final one. An
address with a user or a password inside is refused; `auth_basic` takes them. Tests:
`tests/Http/Client/HttpClientSsrfTest` (over real HTTP),
`tests/Http/Client/GuardedHttpClientPinsResolveOnEachHopTest`,
`tests/Http/Client/GuardedHttpClientAssertsConnectedIpTest`,
`tests/Http/Client/GuardedHttpClientProxyTest`,
`tests/Http/Client/GuardedHttpClientHopRulesTest` and the kit
`tests/Conformance/HttpClientDecoratorDefaultsTest` (FW-023, "HTTP client").

**#15. The resolver, the middleware and the action do not run before login and
capability are decided.** A refused request never reaches the route middleware,
the controller lifecycle, argument coercion or DTO validation: an anonymous
caller gets a 401, not a 422. Tests:
`tests/Http/KernelListenerOrderTest::gateThenMiddlewareThenArguments`,
`tests/Http/KernelListenerOrderTest::anAnonymousCallerGets401NotAValidationError`
and the conformance test `tests/Conformance/AccessInvariantTest`. A host
adapter runs the same kit against its own kernel by overriding
`AccessInvariantConformanceTestCase::createKernel(AccessGate $gate,
callable $middleware, ValueResolverInterface $resolver): HttpKernelInterface` (FW-024).

How a refusal is answered: an Inertia visit gets a 409 with `X-Inertia-Location`
set to the login URL; a client that expects JSON gets a 401 with
`WWW-Authenticate` (`Session` by default; the parameter `middag.auth_challenge`
sets another scheme, and it is read when the container compiles, so a value set
after `HttpKernelFactory::register()` still applies); a browser gets a 303 to the
login URL, and when the request carries a Symfony session the requested page is
saved in it under `TargetPath::KEY` (a request built from PSR-7 carries no
session, so nothing is saved there); a refused capability is a
403 with the code `forbidden`. Each of these is raised through
`RefuseController`, so the answer is the same on Symfony 7.4 and 8.x. The
controller and the services it injects are built before the gate decides, as in
Symfony, so a constructor must do no work with effects. A login path that starts with `/` is relative to
the application entry point and gets the request's base URL; a value with a
scheme and a host is used as given.

`#[Auth]` is repeatable and may target a function (a closure). Declarations are
joined and every one must be granted: login is required if any declaration
requires it, and the capability requirements are the union of all of them. The
declarations come from the whole path of the action (the executed method and its
prototypes, the concrete class, its ancestors, and the traits of all of them);
an opt-out counts only in the body of the concrete class; `#[Auth]` on an
interface is refused with a `LogicException`.

The arguments of Symfony's `#[IsGranted]` that `#[Auth]` does not have: `subject`
(there is no object-level check; a capability is checked in the scope its
declaration gives), `message` (the refusal message is fixed), `statusCode` and
`exceptionCode` (a refusal is 401 or 403, with the codes above), `methods` (a
declaration applies to every HTTP method of the action) and
`validationFailedStatusCode`. Its attribute is a capability key or definition
that the host's checker resolves, not a voter attribute.

**Guarantee index.** Each guarantee has one named test that runs in the suite;
`tests/Security/SecurityDefaultsTest` fails when one of them is renamed or
removed, or when this table stops pointing to it.

| Guarantee | Test |
| --- | --- |
| A route without `#[Auth]` requires login when an authenticator is bound | `tests/Http/Security/AccessDefaultMatrixTest::everyRowOfTheMatrixAnswersItsStatus` |
| A declaration whose port is missing fails the boot | `tests/Http/DependencyInjection/BootFailsOnUnverifiedAuthTest::theBootThrowsAndNamesTheRouteAndTheClass` |
| Access is decided before the middleware, the resolver and the action | `tests/Http/KernelListenerOrderTest::gateThenMiddlewareThenArguments` |
| An unsafe request with a session needs a valid CSRF token | `tests/Integration/CsrfWithoutAuthenticatorTest::aPostWithoutATokenGets403CsrfTokenMismatch` |
| The session cookie is HttpOnly, SameSite=Lax and Secure over HTTPS | `tests/Http/Session/SymfonySessionIntegrationTest::theCookieIsSecureWhenTlsEndsAtPhp` |
| The XSRF-TOKEN cookie is Secure on a secure request | `tests/Http/Inertia/XsrfCookieListenerTest::secureFollowsIsSecureNotTheScheme` |
| Login regenerates the session id and the CSRF tokens | `tests/Http/Auth/SessionAuthenticatorCsrfRotationTest::loginMigratesTheSessionAndClearsTheTokens` |
| Logout invalidates the session | `tests/Http/Auth/SessionAuthenticatorCsrfRotationTest::logoutInvalidatesTheSessionAndClearsTheTokens` |
| With no host, the server keeps the hash of the session id and never the id | `tests/Http/Session/HashedIdSessionHandlerTest::theRecordIsUnderTheHashAndTheSessionGoesOnWorking` |
| A session ends at a fixed time after the login, even in use | `tests/Integration/StandaloneEndSessionsTest::aSessionEndsTwelveHoursAfterTheLoginEvenInUse` |
| Ending the sessions of a person refuses each one and nobody else's, with a store of generations bound | `tests/Integration/StandaloneEndSessionsTest::everySessionOfOnePersonEndsAndOnlyOfThatPerson` |
| A response that used the session is Cache-Control private | `tests/Http/Session/SessionCacheControlListenerTest::aUsedSessionIsPrivateMustRevalidateMaxAgeZero` |
| A server error shows no detail outside debug | `tests/Integration/StandaloneSecurityDefaultsTest::aServerErrorShowsNoDetailOutsideDebug` |
| The Inertia page object is escaped in the HTML document | `tests/Http/Inertia/InertiaResponseTest::htmlBootstrapHexEscapesPropMetacharacters` |
| The error page escapes the message | `tests/Http/DefaultExceptionRendererTest::htmlPageEscapesTheMessageAndDeclaresHtml` |
| Undeclared input fields never reach the validated data | `tests/Http/Request/AbstractFormRequestTest::undeclaredFieldsNeverComeBackInValidated` |
| SQL values are bound, never interpolated | `tests/Database/PdoConnectionAdapterTest::aValueIsBoundAndNeverInterpolatedIntoTheSql` |
| SQL identifiers outside the grammar are refused | `tests/Database/PdoConnectionAdapterTest::recordHelpersRejectAnIdentifierOutsideTheGrammar` |
| The queue never unserializes a payload | `tests/Bus/CommandSerializerSecurityTest::aPhpSerializedBodyOrStampIsNeverUnserialized` |
| Logged errors are redacted and carry no argument values | `tests/Http/EventListener/ErrorListenerRedactionTest::aServerErrorReachesTheHostLoggerRedactedAndWithoutArgumentValues` |
| The redacting logger redacts the context | `tests/Logging/RedactingLoggerTest::theContextIsRedacted` |
| The logger of a channel and the redacting logger hide the known secrets in the text of the message and of the fields | `tests/Logging/LoggedSecretsTest` |
| The e-mail and the phone of a person are hidden by the name of the field, and a document by what the application says | `tests/Logging/LoggedPersonalDataTest` |
| A path outside the filesystem root is refused | `tests/Filesystem/LocalFilesystemTest::testTraversalOutsideRootIsBlockedOnRead` |
| The HTTP client refuses private destinations | `tests/Http/Client/HttpClientSsrfTest::aRefusedDestinationNeverReachesTheServer` |
| A replayed HMAC signature under a fresh timestamp fails | `tests/Security/HmacVerifyFreshTest::replayingAnOldSignatureUnderAFreshHeaderTimestampFails` |
| A payload builder that ignores the timestamp is refused | `tests/Security/HmacVerifyFreshTest::aBuilderThatIgnoresTheTimestampIsRefused` |

**Not included.** The framework does not ship these; the application or the host provides them:
- validation of uploaded files (type, size, content) beyond the constraints a `#[MapUploadedFile]` argument declares;
- a password policy (length, complexity, breach lists); the hasher only limits the length to 4096 bytes.

## Route attributes

`RouteLoader` reads `#[Route]` with Symfony's `AttributeClassLoader`, so a
route is built as Symfony builds it, with three deliberate exceptions:

- A route with a `condition` throws a `LogicException` when it is loaded if
  `symfony/expression-language` is missing; Symfony throws only when a request
  reaches the matcher for that route.
- The kernel's `matchRequest()` keeps the kernel's own request context, so an
  explicit base path the host set is kept; Symfony rebuilds the context from
  the request.
- Four of Symfony's own route attributes are refused when the routes load,
  with a `LogicException` that names the route and the action:
  `#[RateLimit]`, `#[Serialize]`, `#[IsSignatureValid]` and `#[Lock]`
  (`Symfony\Component\HttpKernel\Attribute\*`). This kernel registers no
  listener for them, so leaving them in place would do nothing silently;
  failing at load time says so. Write the same rule as a route middleware
  (`#[Middleware]`, see [HTTP kernel](#http-kernel)), or apply it in the
  controller. Every other Symfony route attribute the kernel does support is
  unaffected.

Otherwise:

- Every argument applies: `methods`, `requirements`, `defaults`, `host`,
  `schemes`, `condition`, `options`, `utf8`, `priority`, `alias`, a localized
  path (`['en' => '/about', 'fr' => '/a-propos']` gives `about.en` and
  `about.fr`, each with its `_locale`) and `env`.
- A class-level `#[Route]` gives the path prefix and the name prefix, and its
  `methods`, `requirements`, `defaults`, `host`, `schemes` and `condition`
  apply to every route of the class: `methods` and `schemes` are merged with
  the method's; `requirements`, `defaults` and `options` are merged key by key,
  the method's value winning for the same key; `host` and `condition` are
  replaced by the method's when it sets one. The prefix and
  the path are concatenated, so `/api` with an empty path is `/api`.
- A route without `name` gets the lowercased class and method
  (`app_controller_course_index`); further unnamed routes on the same method
  get `_1`, `_2`. A method that declares a single route also gets the alias
  `Class::method`.
- A method parameter with a default value makes its placeholder optional.
- An invokable class with `#[Route]` only on the class registers that route
  for `__invoke`, with the class name as alias.
- `requirements` without a placeholder key are refused with an
  `InvalidArgumentException`.
- A route or class that declares `env` is loaded only in one of those
  environments (see [Route env](#route-env)).
- `condition` is evaluated by Symfony's matcher against the request, as in
  Symfony: the expression sees `context` (the `RequestContext`), `request`
  (the HttpFoundation `Request`) and `params` (the matched route
  parameters), so `request.headers.get('X-Flag') == '1'` works. The
  `env()` and `service()` functions of the full-stack framework are not
  available. A CORS preflight matches the route with a copy of the preflight
  request that carries the requested method: `request` has the preflight's
  headers, and `request.getMethod()` and `context.getMethod()` give the
  requested method.
- A condition protects nothing: it chooses the route, so it runs before the
  access check, for every caller. It must not read data of a person nor change
  anything. Who has to protect a route uses `#[Auth]`.
- A condition needs `symfony/expression-language`, which the framework only
  suggests. Without it, loading a route that has a condition (its own or the
  class's) throws a `LogicException` with Symfony's message (it ends with
  `Try running "composer require symfony/expression-language".`) when the
  route loads, not when a request reaches it.

The `_controller` default is the array `[class, method]` (`[class,
'__invoke']` for an invokable class), and the routes are added to the given
`RouteCollection` with their priority and aliases. The loader registers no
controller: a routed controller must already be a service of the container it
is given (in practice `middag.controller_locator`), and the loader never calls
`setPublic(true)`. A class that is not a service is refused with a
`LogicException` that names it, as is a static routed action. `loadRoutes()`
with a null class loads nothing and throws an `InvalidArgumentException` for a
class that does not exist or is abstract; `discoverRoutes()` skips abstract
classes. How to make a controller a service is in
[Request input and forms](#request-input-and-forms).

Every consumer of the collection reads the same `_controller`: the HTTP kernel
dispatches it, a host page that matches a path itself calls `[class, method]`
on the controller the container holds, and a host REST registrar walks the
`RouteCollection` and destructures `[$class, $method]` from each route.
Matching is Symfony's `RedirectableUrlMatcher` through the kernel: an unknown
path answers 404, a known path with another method 405 with Symfony's `Allow`
list, `HEAD` is served by a `GET` route without a body, a `GET` or `HEAD`
request that differs only by a trailing slash, or that reaches an `https`
route over `http`, is redirected (301) keeping the host, a non-default port
and the query string, and a route with a higher `priority` is tried first.

### Auth: the user id is `int|string`

`AuthenticatorInterface::login()` takes `int|string`, and `id()`,
`UserContextResolverInterface::getCurrentUserId()` and `UserContextStamp`
carry `int|string|null`, so a host whose users are identified by a UUID works
without a cast. The host converts: an adapter whose ids are integers narrows
the return types to `?int` (a return type may narrow; `login()` cannot, because
a parameter type is contravariant), and a consumer of the stamp that needs an
integer converts it. `UserContextStamp` refuses an empty string with an
`InvalidArgumentException`. `CommandSerializer` writes the id as it is and reads
it back with the type it was written with (a numeric string stays a string);
`null`, an integer and a non-empty string are accepted, and anything else makes
the decode fail with `MiddagInfrastructureException` as its cause.

While a person acts as another one, the id is the one of the other person.
`UserContextResolverInterface::getImpersonation()` and
`UserContextStamp::getImpersonation()` answer `?Impersonation`: who acts, and the
limit of the entry as named identifiers. A stamp with an impersonation and no
user id is refused with an `InvalidArgumentException`. A row that lost part of
it does not decode.

The standalone
`SessionCapabilityChecker` grants only the system scope, from the capability
keys that the `CapabilitySourceInterface` of the application gives, read once in
each main request. The keys that `login()` received under
`attributes['capabilities']` are data for the screen and grant nothing.

### Route env

`RouteLoader` takes the environment as its constructor argument,
`new RouteLoader(env: 'dev')`, and applies it as Symfony's
`AttributeClassLoader` does:

- The accepted values are Symfony's short names: `dev`, `test` and `prod`.
  `#[Route(env: ...)]` takes one of them or a list.
- A route, or a class whose `#[Route]` declares `env`, is loaded only when the
  loader's env is one of the declared values. A route without `env` is loaded
  in every environment.
- With the default `env: null`, every route and class that declares `env` is
  skipped.
- A route that is not loaded does not exist: its URL answers 404 like any
  unknown path, never 403 or 405.

The value comes from whoever builds the `RouteLoader`: a host adapter passes
its own environment mapped to these names, and a standalone app passes the
value it runs in. An adapter that builds its loader without `env` loads no
env-bound route. `Shared\Util\Environment` already speaks these names
(`dev`, `test`, `prod`; an unknown value counts as `prod`), and
`RouteEnvironment::fromFrameworkEnvironment()` passes them through. The
adapter reports its raw host signal (a Moodle config value, the WordPress
environment type) through the `Environment` hook, and the framework
normalizes it; the adapter never maps it.

## Route sources

**Routes are born at warm-up.** Every route comes from a route source that is
evaluated while the router is built: `Http\Contract\RouteLoaderInterface`
(`@api`) and the loaders of the host adapter. Changing the `RouteCollection`
after the router is built is **not supported**.

- **A route source is the supported way to add a route.** A host adapter, an
  extension package of a third party or a host hook file registers a loader,
  and the loader is asked for its routes while the router is being built. How
  it finds them is its own business: a `#[Route]` attribute, a table of its
  own, a file the host reads. **The contract is the moment, not the
  mechanism.**
- **The matcher may be compiled and cached in a `2.x` MINOR.** Dumping the
  matcher once at warm-up, next to the container `Kernel\ContainerFactory`
  already dumps, breaks no `@api` signature and does not break this contract:
  it is the reason the contract is written down. With `kernel.debug` true the
  router is rebuilt, so a change to a route source is seen on the next
  request, as in Symfony.
- **Mutating the live `RouteCollection` after the router is built is
  unsupported, and nothing stops it.** `HttpKernelFactory` rebuilds the
  matcher on every request today, so a route written into the collection after
  the container is compiled still matches. That it works is a property of the
  current build, not a promise, and it is exactly what a cached matcher would
  end silently. Code that relies on it is relying on an accident; move it to a
  route source.

Implementing the cache is **not** part of `2.0.0` and is out of this library's
scope for now; a product may implement its own on top of this contract.
`tests/Http/KernelRouteSourceContractTest.php` holds the contract to its word:
the kernel answers the routing regression cases identically with the matcher it
rebuilds today and with one compiled by Symfony's `CompiledUrlMatcherDumper`
from the same warm-up collection, redirects and `Allow` lists included.

## Route arguments

A route parameter reaches an argument of the same name, for a controller
action and for a route closure alike, through Symfony's `ArgumentResolver`: a
closure is never called with the matched parameters spread by position, so a
route default that is not a placeholder (`_format`, `_locale`) does not shift
its arguments. A route closure can take the `Request`, the route values and a
mapped DTO; it cannot take a service, because it is not a service subscriber:
asking for one is an explicit `LogicException` that names the closure and the
argument, never `null` and never a
generic 500. A controller that is not registered as a service, with a service
argument, gets the same kind of error.

When the argument is typed `int`, `float`, `bool` or `string`, the value is
coerced as Symfony 8.1's `RequestAttributeValueResolver` coerces it, on 7.4
too: `06` reaches an `int` as `6`. The exception is a fraction for an `int`, which
Symfony cuts and this library refuses. A value that
cannot be coerced (`abc`, a fraction such as `1.5` or an overflowing number for
an `int`, `maybe` for a `bool`) is a `NotFoundHttpException`, so the response
is a 404 and the action does not run. A `null` value reaches a nullable
argument as `null`. The route middleware of a route runs before any argument is
resolved, so a middleware that refuses the request answers before a route value
is coerced.

The other arguments follow Symfony's own resolvers:

- backed enum, `DateTime*` and uid arguments from a route value
  (`BackedEnumValueResolver`, `DateTimeValueResolver`, `UidValueResolver`); a
  value that is no case, no date or no uid is a 404;
- a variadic argument gets the route value, which is an array that only a
  listener or a default can set, never the URL; an element of the wrong type is
  a developer error and answers 500 (`VariadicValueResolver`);
- an argument with no value gets its default, or `null` when it is typed and
  nullable and not variadic (`DefaultValueResolver`); an untyped argument that
  nothing fills is a `RuntimeException` with Symfony's message;
- `Request`, the session and, tagged, the Inertia entry point, a form and a form
  request, by the framework's resolvers.

Symfony's value resolver attributes work: `#[MapQueryParameter]`,
`#[MapQueryString]`, `#[MapRequestPayload]`, `#[MapUploadedFile]`,
`#[MapDateTime]` and `#[ValueResolver]`, on an action and on a closure. A DTO is
mapped by `#[MapRequestPayload]` (the body only) or `#[MapQueryString]` (the
query only), with the request serializer: snake_case wire names, a
`#[SerializedName]` first, JSON and form bodies, a 415 for a body it cannot
decode. A `''` is not turned into `null` and there is no scalar coercion of the
framework's own on a DTO. When a field fails to denormalize, Symfony skips
validation; the framework validates the partly built object as well, so one 422
carries the type errors and the constraint errors together, in the order of the
DTO's properties. A 422 from `#[Map*]` is the validation response of
[Error responses](#error-responses); any other status passes through.
`#[ValidatedDto]` and its hydrator are gone: use `#[MapRequestPayload]`, or a
form request.

## Controller return values

A controller action or a route handler normally returns a Symfony `Response`.
The framework adds one `kernel.view` listener for JSON, the one place it differs
from Symfony's `HttpKernel`, which has no view without a listener: an array, a
`JsonSerializable` or any other object becomes a `JsonResponse` (an object
without `jsonSerialize()` is encoded through its public properties, as
`json_encode()` does). Anything else, `null` or a scalar, is Symfony's
`ControllerDoesNotReturnResponseException`, a `LogicException`, with Symfony's
message (`it returned null. Did you forget to add a return statement`, or
`it returned a string ("hello")`), so the response is a 500: an action that
forgot its `return` fails instead of answering 200 with `{}`. On Symfony 8.x an
action declared `: void` is a 204, Symfony's rule, which the framework leaves as
it is. The rule is the same with and without route middleware, for an action and
for a route closure.

## Controller base

`Http\Controller\AbstractController` is the base the host adapters extend.

- The helpers that share a name with Symfony's `AbstractController` share its
  signature and behaviour: `redirect(string $url, int $status = 302)`,
  `redirectToRoute(string $route, array $parameters = [], int $status = 302)`,
  `generateUrl(string $route, array $parameters = [], int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH)`
  and `createNotFoundException(string $message = 'Not Found', ?Throwable $previous = null)`.
  A route name with no route throws Symfony's `RouteNotFoundException`;
  `generateUrl()` and `redirectToRoute()` throw a `LogicException` when no
  `UrlGeneratorInterface` is subscribed. They never return an empty URL.
- The base implements Symfony's `ServiceSubscriberInterface`, as Symfony's
  `AbstractController`. `getSubscribedServices()` returns optional entries
  keyed by class: `UrlGeneratorInterface`, `RequestStack` and the framework's
  `RequestStack` (read by `flash()`, which throws a `LogicException` when the
  current request has no session or its session has no flash bag, as Symfony's
  `addFlash()` without a session). A subclass extends the list with
  `array_merge(parent::getSubscribedServices(), [...])`. The helpers read only
  subscribed ids.
- `container()` is `final protected` and returns the container the helpers
  read. Without a container it throws a `LogicException` saying the controller
  was built outside the resolver and is not registered as a service
  subscriber. A host base inherits `container()` and does not redeclare it.
- On an Inertia request (`X-Inertia`), a 301 or 302 answered after `PUT`, `PATCH`
  or `DELETE` becomes 303; a redirect after `POST` keeps its status, and so does
  any response to a request that is not an Inertia visit. A write that must be
  followed by a `GET` passes `Response::HTTP_SEE_OTHER` to `redirectToRoute()`
  or `redirect()`.
- `jsonResponse()`, `flash()` and `redirectBack(int $status = 303, string $fallback = '/')`
  keep their own names. `redirectBack()` follows the `Referer` only when it is
  absolute and has the scheme, host and port of the request, and then only its
  path and query, which must be a local path (one leading `/`, no `//`, no `\`,
  no control character, no segment `.` or `..`, at most 2,048 bytes); anything else goes to `$fallback`. The 303 after a
  failed validation applies the same rule, and its fallback is `/` with no base
  path. Behind a proxy that ends TLS without trusted proxies the request has the
  `http` scheme while the `Referer` has `https`, so every `Referer` goes to the
  fallback: safe, and fixed by configuring the trusted proxies.
  `render()` is not part of the base: each host adapter renders its own way.
- `setContainer()` (`#[Required]`) only stores the container and returns the
  previous one, as Symfony's; `ContainerAwareInterface::setContainer()` has
  the same signature. `setRequest()` stores the
  request the kernel dispatches and runs the `initializeRequest()` hook, which
  fills `$params` and `$payload` from it; the controller never builds a
  request from the PHP globals.
- Host extension points: `handle()` (the adapter's page flow, never called by
  the kernel) and `initializeRequest()` (a subclass calls the parent). The base
  carries no access code and no `setRequireLogin()` or `setRequireCapabilities()`:
  a controller declares `#[Auth]` and the gate decides before it runs.
- `isInertiaRequest()`, `inertiaLocation()` and `inertiaRedirect()` delegate
  to `InertiaAdapter`.
- `Http\Controller\ApiResponses` is the trait with the API helpers:
  `errorResponse()`, `created()`, `noContent()`, `notFound()`, `forbidden()`
  and `unauthorized()`. `AbstractApiController` uses it, and so can a host API
  base that extends the host page base instead. A class that uses it extends
  `AbstractController` and provides `jsonResponse()`.
- `errorResponse()` writes the error envelope of [Error responses](#error-responses).
  The `$debug` argument of `errorResponse()` reaches the body, as `debug`, only
  for a 5xx answered while the kernel runs with debug on (`kernel.debug` set before `KernelPasses::register()`), the rule the exception
  renderer follows. Otherwise it is dropped.

## Error responses

The kernel maps a failure to a status and a log line with Symfony's
`ErrorListener`, and a listener of the framework hands the result
to `DefaultExceptionRenderer` (or the host's `ExceptionRendererInterface`),
which writes the body. Status, log and body are three separate steps:

- **Status precedence.** First the host's mapping (`middag.exceptions_mapping`),
  then the exception's own status (`HttpExceptionInterface::getStatusCode()`:
  every `MiddagException` is one, a `MiddagException` that returns 409 is a 409),
  then `#[WithHttpStatus]` on a class the framework does not own (`418` for
  `#[WithHttpStatus(418)]`), then 500. A request exception from HttpFoundation
  (`RequestExceptionInterface`: an invalid `Host`, a malformed JSON body, an
  invalid method override) is a `400 Bad Request`. A routing failure is
  Symfony's: 404, or 405 with `Allow`, with the status text as the message
  (`Not Found`, `Method Not Allowed`). The renderer reads the class of the
  original exception through `getPrevious()`, so a wrapped exception keeps its
  error code.
- **One log line.** `ErrorListener` writes it, once, at the level of the host's
  mapping, then `#[WithLogLevel]`, then the default (`error` for a 5xx; a 400, a
  404 and a 405 never log at `warning` or above). A renderer never logs. The
  logger is `FailSafeLogger(RedactingLogger(inner))`: a context key such as
  `password` or `token` reaches the log redacted, the trace carries no argument
  values, and a logger that throws does not change the response.
- **The line of `MiddagLineFormatter`** is `[date] [origin] [actor] LEVEL: message`, and a
  program may read it so: these five keep their place and their order until the next
  MAJOR. What comes after them, the context in JSON, may gain fields, and a long text may
  be cut.
- **Envelope.** A JSON error has one shape, `{success: false, error, message}`,
  whoever writes it: `DefaultExceptionRenderer`, the 422 of a failed validation
  (which adds `errors`) and `ApiResponses::errorResponse()`. `error` is a
  machine code from one table, the same for a `MiddagException`, a Symfony HTTP
  exception, any other throwable and `errorResponse()`:

  | Status | `error` |
  |---|---|
  | any 5xx, a `MiddagException` and an untyped throwable included | `server_error` |
  | 401 | `unauthorized` |
  | 403 | `forbidden` |
  | 404 | `not_found` |
  | 405 | `method_not_allowed` |
  | 409 | `conflict` |
  | 422 | `validation_failed` |
  | 429 | `rate_limited` |
  | any other 4xx | `http_error` |
  | 403 from the CSRF check (`MiddagCsrfTokenMismatchException`) | `csrf_token_mismatch` |

  `ApiErrorResponseKernelTest` tests each line of the table.
- **problem+json.** A request whose `Accept` lists `application/problem+json`
  (never an Inertia visit) gets RFC 9457 instead of the envelope: `type`
  (`urn:middag:error:<error code>`), `title` (the status text), `status`,
  `detail` (the message), `code`, and on a 422 `violations`, each with
  `propertyPath` and `title`, in the shape of Symfony's
  `ConstraintViolationListNormalizer`. The same exception with and without the
  `Accept` gives the two formats (`ProblemJsonRendererTest`).
- **Messages.** Below 500 the response carries the exception's message: a
  `MiddagException`'s own, or a Symfony HTTP exception's (its status text when
  that is empty). A request exception's message, which may echo client input,
  stays on the wrapped exception; the response says `Bad Request`. A foreign
  exception wrapped by the bus shows the status text, not its message. From 500,
  without debug, the response carries only a generic message (`Server Error`
  for a 500, the status text for any other 5xx), whatever the exception says,
  and no class and no trace. This holds for the envelope and for problem+json.
- **JSON client.** `Http\Request\ExpectsJson::check()` is the one detection: an
  Inertia visit is never JSON; any other request is JSON when it is XHR, when it
  sends JSON, when it asks for `application/problem+json`, when its preferred
  format is JSON or built on it, or when the route's `_format` is `json`. The
  access gate, the renderer and `AbstractController::isJson()` call it.
  `AbstractApiController` always answers JSON.
- **Debug** is the host's decision, the `kernel.debug` parameter set before
  `KernelPasses::register()`, `false` when unset. The environment
  (`$_ENV['APP_DEBUG']`, the `MIDDAG_DEBUG` constant) is never read. With debug,
  a 5xx JSON body adds a `debug` object (message, class, file, trace) and a
  browser gets the developer page. A fatal error, which has no exception, adds
  a `debug` object of only `{message, file}` (`file` is `file:line`) next to
  the `reference` correlation code. A 4xx response never carries debug detail,
  and problem+json never does.
- `handle()` with `$catch` false catches nothing, as Symfony's `HttpKernel`
  does.

## Response finalization

Every response the kernel returns, success or error alike (the gate's refusals,
a failed validation and a mapped exception included), is finalized by
`kernel.response` listeners, in this order (the event map of the kernel record
has the priorities):

1. the cache headers of the action's `#[Cache]` (Symfony's attribute, applied by
   Symfony's own listener): only when the call reached the action, only for a
   status Symfony lists as cacheable (200, 203, 300, 301, 302, 304, 404, 410),
   the directives and the `Expires` and `Vary` the controller set win. A 401,
   422 or 500 therefore carries no `#[Cache]` directive and no `#[Cache]` `vary`,
   as in Symfony. `etag`, `lastModified` and `if` are expressions: they need
   `symfony/expression-language`, and without it the routes fail when they load,
   naming the package. Which of a class's and a method's `#[Cache]` wins is the
   installed Symfony's: on 8.x the class wins for `noStore`, on 7.4 the method;
   the framework does not wrap either listener;
2. `Response::prepare()` (a HEAD request gets no body, a 204 or 304 has no body
   nor `Content-Type`, a `text/*` type carries its charset, cookies are `Secure`
   by default on HTTPS);
3. the action's `#[Cors]`: `Access-Control-Allow-Origin`,
   `Access-Control-Allow-Credentials`, `Access-Control-Expose-Headers` and
   `Vary: Origin`, on the 401, 422 and 500 too;
4. `Vary: X-Inertia` and, earlier, the 303 upgrade of an Inertia redirect (see
   [Inertia](#inertia)).

The `Vary` of Inertia and of CORS is added below Symfony 7.4's `#[Cache]`
listener on purpose: that listener skips the `vary` of an attribute once the
response already has a `Vary` header, so a `Vary` added above it would drop
`#[Cache(vary: [...])]`. `KernelVaryTest` pins the same result on 7.4 and 8.x.

A CORS preflight (an `OPTIONS` request with `Origin` and
`Access-Control-Request-Method`) is answered only for a route whose action
carries `#[Cors]`: the route is matched by path with the requested method,
before authentication, and the answer is a 204 with the attribute's policy. Two
cases are documented exceptions, each with a test:

- A preflight the policy refuses (an origin outside the list, a method outside
  `methods`) is still a 204, with no `Access-Control-Allow-*` header, so the
  browser blocks the actual request (`CorsListenerTest`,
  `aRefusedOriginIsA204WithoutCorsHeaders`).
- A `#[Cors]` with no `headers` sends no `Access-Control-Allow-Headers`, so the
  browser allows only the CORS-safelisted request headers
  (`aPolicyWithoutHeadersSendsNoAllowHeaders`).

The route's host and scheme restrictions apply: a preflight over another scheme,
or on a path that differs from the route only by its trailing slash, is not
answered, because the actual request would get a redirect there. Any other
`OPTIONS` request is matched like any other method, so it usually gets a 405
with `Allow`, or a 404. A policy with specific origins never reflects another
origin, and the wildcard origin cannot be combined with credentials. A `GET` or
`HEAD` that differs from a route only by a trailing slash, or that reaches an
`https` route over `http`, gets the status of Symfony's permanent redirect, a
301, from the matcher's own decision (`RedirectingUrlMatcher::REDIRECT_STATUS`).

## Inertia

The Inertia server side follows the protocol (https://inertiajs.com/the-protocol)
one item at a time; `InertiaProtocolConformanceTest` has a row for each, with the
section of the specification in its docblock:

- `InertiaResponse` builds the page object (component, props, url, version):
  HTML with the page in `data-page` for a first visit, JSON with `X-Inertia:
  true` for a visit. Partial reloads read `X-Inertia-Partial-Component`,
  `X-Inertia-Partial-Data` and `X-Inertia-Partial-Except`; deferred and merge
  props are announced by group.
- `InertiaResponseListener` runs on `kernel.response` in two steps:
  `upgradeRedirect` (priority 20) turns a 301 or 302 into a 303 after `PUT`,
  `PATCH` or `DELETE` on an Inertia request, and `addVary` (-20) adds
  `Vary: X-Inertia` to every response. A `409` with `X-Inertia-Location` answers
  a `GET` whose `X-Inertia-Version` is stale (the version is
  `{contract}.{build}`, so a page contract change of middag-io/ui is stale as
  a build change is); the location is the URL the
  browser is on (scheme, host and request URI), as the page's `url` is. The access gate answers an
  unauthenticated Inertia visit with that 409 to the login path.
- A page is built only on `kernel.view` by `InertiaRequestListener::onView`
  of the plugin's own kernel, for the main request it recorded.
  `InertiaAdapter::render()` and `InertiaAdapter::page()` return the
  `InertiaResponse` unconverted, as `InertiaFactory::render()` and
  `InertiaFactory::page()` do; the controller returns it. Any other request (a
  sub-request, a guest plugin inside another plugin's request) gets a
  `LogicException` before the shared props are read.
  `InertiaResponse::toResponse()` is `@internal`: only the listener calls it.
- The protocol runs on the request the kernel dispatched. `InertiaResponse`
  takes it from the request stack (`InertiaFactory` holds the stack) or from its
  constructor, and throws a `LogicException` when there is none: it never builds
  one from the PHP globals. `InertiaAdapter::location()` takes an optional
  request and, without one, treats the visit as a plain browser visit.
- `InertiaFactory::setAppId()` accepts a letter followed by letters, digits, `_`
  or `-` and throws an `InvalidArgumentException` for anything else; the id and
  the `data-page` payload are escaped in every output path, and the page JSON
  cannot end the script element.
- An Inertia visit is never answered with JSON errors (`ExpectsJson`), and the
  validation failure of `#[Map*]` or a form is the flash and a 303 back, not a
  422 body.
- Both closures of `InertiaConfiguration` receive the current request (the
  main request `InertiaRequestListener` serves) as their last argument:
  `urlGenerator(string $route, array $parameters, Request $request): string`
  and `htmlBootstrap(array $page, string $json, Request $request): Response`.
  No closure receives the container: a closure reads a service through its own
  `use` list. A closure written for the earlier signatures, without the
  request, keeps working, because PHP passes the extra argument to a closure
  that does not declare it.
- Shared props come only from services that implement
  `SharedPropsProviderInterface::provide(Request $request): array`. The
  interface autoconfigures the tag `middag.inertia.shared_props`
  (`SharedPropsProviderInterface::TAG`); a provider is a private service that
  `InertiaRequestListener` reaches through the tagged iterator of its own
  container, in the order of the tag's `priority` attribute (highest first).
  The listener calls the providers once, on the main request of a kernel with
  a configuration, and shares each returned key; a value that costs anything
  is returned as a `Closure`, resolved when the page is built. Two providers
  that return the same key throw a `LogicException` naming both services,
  before anything is shared. The keys `flash`, `errors` and `csrfToken` are
  reserved for the framework's `FlashShareListener` and
  `CsrfTokenShareListener`: a provider that returns one throws a
  `LogicException` naming the provider and the listener that owns the key. A
  provider of another plugin's container never reaches the page.

## Form conditions

`AbstractField::visibleWhen()`, `hiddenWhen()`, `requiredWhen()` and
`disabledWhen()` take a `ConditionOperator` and a value. Every kind reaches
the client as a `middag-io/ui` `FormCondition`. The server applies
all of them again, to the values received.

- **A field that `disabledWhen()` turns off is not required,** on the screen and on the
  server. It is not left out: a value sent for it arrives, and is checked. To leave it
  out, hide it.
- **A hidden field is not required, and a value sent for it is left out.** It is
  not validated, and `AbstractForm::validated()` has no key for it, which says
  "leave it as it is". `AbstractForm::state()` keeps what was sent, to show the
  form again after an error, with each text as it was typed.
- **Erasing the old value is asked for by the form.** `AbstractForm::clearedFields()`
  names the hidden fields that whoever saves should empty. It is an empty list
  unless the form overrides `clearsHiddenFields()` to return `true`, and while the
  form is not sent or has an error. A read-only or display field is never in it.
- A field that depends on a hidden one reads it as not sent. When fields depend
  on each other in a circle and no answer holds, what was received decides.
- A condition on a read-only or display field reads its default, which is what
  the form shows, and never a value sent.
- A field that declares several conditions of the same kind to show or to hide
  uses the last one, the only one that reaches the client.

The operators have these semantics:

- `exists`: the field has a value that is not null. An empty text field has `''`
  on the screen, so for a text `exists` always holds, on the client and on the
  server. To ask whether something was typed, use `empty` the other way around:
  `hiddenWhen('note', ConditionOperator::Empty, null)`.
- `matches`: the value is a regular expression pattern in the subset that
  ECMAScript without flags and PCRE share, without delimiters or flags
  (`'^[a-z]+$'`, not `'/^[a-z]+$/i'`). It reaches the wire unchanged. The
  server adds the delimiters itself and translates the pattern so it matches
  as the client's `new RegExp(pattern)` does: `\d`, `\w` and `\b` are
  ASCII-only, `\s` and `.` use the ECMAScript sets, `\uXXXX` is a code point,
  `[]` never matches and `[^]` matches any character. PCRE-only syntax
  (inline flags such as `(?i)`, `(*VERB)`, `\Q...\E`, `\A`, `\z`,
  `\p{..}`, `\x{..}`, possessive quantifiers, atomic groups) and `\S` beside a
  `-` inside a class are refused when the field is built, with the reason: the
  condition would never hold on the server. A field value that is not a string
  evaluates to false. The server matches
  by code point, so a character outside the Basic Multilingual Plane counts
  as one character, where ECMAScript without the `u` flag sees two.
- `equals`, `not_equals`, `in` and `not_in` compare as text, as the client
  does: `18` and `'18'` are the same. A missing field, null and `''` are the
  same.
- `gt`, `gte`, `lt` and `lte` compare as numbers. When one side is missing or
  is not a number, such as a date, the answer is no.
- `truthy` and `falsy`: falsy is null, false, 0, `'0'`, `''` and `[]`;
  everything else is truthy.
- `empty`: a missing field, null, `''` or `[]`. 0, `'0'` and false are not
  empty.

## Container

`Kernel\ContainerFactory::build()` and `getContainer()` are typed with
Symfony's `Symfony\Component\DependencyInjection\ContainerInterface`.

- Services are private by default: discovered services and framework
  defaults are reached by injection or through a Symfony service locator,
  never by id from outside. What is public: the ids tagged
  `middag.host_entry`, the ids the `HostVisibilityPass` constructor lists
  (`KernelPasses::register()` lists `HttpKernelInterface`, `RequestStack`,
  `validator`, `LoggerInterface`, `middag.hook_register_locator` and
  `HookManagerInterface`), the facade
  accessors, the controllers (Symfony's controller argument pass) and the
  synthetic services, which Symfony requires public. A host that reads one of
  its own services by id tags it `middag.host_entry`.
- `Privacy\PersonalData` is a host entry: the privacy tool of a host reads it by
  its class name. The places it calls are tagged `middag.personal_data_place`
  (`PersonalData::PLACE_TAG`) by autoconfiguration, and stay private.
- `setPublic(true)` appears in `src/` only in `HostVisibilityPass`, in the
  synthetic definitions of `ContainerFactory` and in the test-only locator
  of `TestServiceContainerPass`
  (`tests/Architecture/SetPublicOnlyInHostVisibilityPassTest`).
- Module hooks (`HookRegisterInterface` services) are tagged
  `middag.hook_register` by autoconfiguration and reached by module boot
  through the `middag.hook_register_locator` locator
  (`KernelPasses::HOOK_REGISTER_TAG`, `KernelPasses::HOOK_REGISTER_LOCATOR`).
  A module runs only the registers it lists in `AbstractModule::HOOKS`, once
  per boot, passing the container's `HookManagerInterface`; the namespace of a
  register plays no part. A listed class that is not a register service, or a
  container with no hook manager, fails the boot.
- `new ContainerFactory(cacheDirectory: $dir, debug: $debug)`: with a cache
  directory, the compiled container is dumped with `PhpDumper` into a
  `ConfigCache` whose file name carries the environment and the debug flag
  (`MiddagContainer<Env>[Debug].php`), and a later boot loads the dumped class
  without compiling or calling `configure()`. With debug on, resources are
  tracked and a changed source refreshes the dump; with debug off, the dump is
  trusted until the directory is cleared. Without a cache directory the
  container is compiled on every boot, with no resource tracking, and the
  object returned is a compiled `ContainerBuilder`.
- Several dumped containers load in one process (a refreshed dump, or two
  plugins), each with the same `#[Lazy]` service. On PHP 8.3 each dump
  declares its own lazy ghost class, named after the dumped container class;
  on 8.4 and later native lazy objects are used and no ghost class exists.
- Do not call builder-only methods (definitions, tags, compiler passes) on the
  returned container: with a cache directory it is the dumped class.
- `registerModules($modules, $container)` runs `register()` of each module and
  returns the ones to hand to `bootModules()`. Both run under the
  `BootFailurePolicyInterface` of the constructor: with none, a failure stops
  the start. A module that depends on an isolated one is not booted.
- `new BootIsolateFailurePolicy($logger, thirdParty: [...], isolateOurs: false)`
  isolates the modules listed, by class, as of a third party, and stops the
  start for any other one. `isolateOurs: true` isolates every module.
- The graph is configured in `BootstrapInterface::configure()`, which receives
  the `ContainerBuilder` before compilation.
- `build()` runs, in this order: the synthetic placeholders;
  `Kernel\ServiceDiscovery::register()` when a project root is given; the
  host's `configure()`; `Kernel\FrameworkDefaults::register()`; and
  `Kernel\Container\KernelPasses::register()`. A definition the host makes in
  `configure()` replaces a discovered one with the same id, as later
  definitions do in Symfony. The defaults are guarded, so a binding the host or
  the component already made wins.
- `build($bootstrap, $synthetics, $projectRoot, $namespace, string $sourceDirectory = 'src')`:
  the namespace is the PSR-4 prefix of `{$projectRoot}/{$sourceDirectory}`.
  When it is null, `build()` reads it from the `autoload.psr-4` entry of
  `{$projectRoot}/composer.json` that maps that directory, and fails with a
  `LogicException` that says how to pass it. `build()` passes
  `$sourceDirectory` to discovery (see below).

### Test-services locator

`Kernel\Container\TestServiceContainerPass` (`@api`) gives a test the
private services, as Symfony's `test.service_container` does. Decision and
tests: `docs/decisions/FW-022-container-discovery-and-facades.md`,
"Test-services locator".

- In the `test` environment only, `KernelPasses::register()` adds it, and
  the container has one more public id, `test.service_container`
  (`TestServiceContainerPass::ID`): a PSR-11 service locator of the private
  definitions and aliases that survive removal.
  `$container->get(TestServiceContainerPass::ID)->get($id)` returns the same
  instance the container injects.
- In `dev` and `prod` the id does not exist. Never read it from component
  code.
- The locator keeps no service alive: a service that nothing injects is
  removed by the compile and is not in it.
- `TestServiceContainerPass::register(ContainerBuilder $container, string $environment): void`
  adds the two phases (`TYPE_BEFORE_REMOVING` at
  `TestServiceContainerPass::PRIORITY` = -32, then `TYPE_AFTER_REMOVING`)
  when `$environment` is `test`, and nothing otherwise. A host that builds
  its own `ContainerBuilder` gets it through `KernelPasses::register()`.
- A module cannot register it: the module pass window (11 to 99 in
  `TYPE_BEFORE_OPTIMIZATION`) refuses both phases, in every environment.

### Service discovery

`Kernel\ServiceDiscovery::register($builder, $projectRoot, $namespace, $exclude, string $sourceDirectory = 'src')`
registers every class under `{$projectRoot}/{$sourceDirectory}` through
Symfony's `FileLoader::registerClasses()`, autowired and autoconfigured, as
private services:

- `$sourceDirectory` (also on `ServiceDiscovery::namespaceFromComposer()`) is
  a directory relative to the project root, `classes` on a Moodle plugin. An
  empty value, an absolute path, a stream URL, or one with a `.` or `..`
  segment throws `InvalidArgumentException`. A missing directory fails with a
  `LogicException`.
- The `exclude` globs are relative to the source directory. The default,
  `ServiceDiscovery::DEFAULT_EXCLUDE`, skips `Entity`, `Dto` and
  `Domain/Model` directories at any depth. Passing a list replaces it.
- Symfony's `#[Exclude]`, `#[When]` and `#[WhenNot]` decide per class, with
  the framework environment (`dev`, `test`, `prod`). `#[AsAlias]`, `#[Lazy]`,
  `#[Autowire]`, `#[Target]` and the other Symfony DI attributes work as in
  Symfony. A project interface with exactly one discovered implementation is
  aliased to it.
- `ServiceDiscovery::leftOut(ContainerBuilder $container)` returns, sorted,
  the classes that `#[When]` or `#[WhenNot]` kept out of a production
  container, and an empty list in any other environment. `ContainerFactory`
  reads it before the compile and writes them in one warning, once for each
  compile. A host that builds its own `ContainerBuilder` does the same.
- There is no suffix rule. A class under the source directory that cannot be autowired (a
  scalar constructor argument without a default, a private constructor) fails
  the compile with Symfony's message. Exclude it with `#[Exclude]` or a glob.
- `config/services.php`, when present, is loaded after discovery, so its
  definitions win.
- Facade classes are never services: `register()` returns them, for
  `KernelPasses::register()`.
- Discovered services and the default bindings are private, as described in
  the Container section: the framework reads them through injection, locators
  and the host visibility pass, and a host reads only the ids published
  there.
- A host that builds its own `ContainerBuilder` calls `ServiceDiscovery::register()`,
  then its own definitions, then `FrameworkDefaults::register()`, then
  `KernelPasses::register()` with the facades both returned.

### Events

`Kernel\Container\KernelPasses::register($builder, $facades)` registers
Symfony's event dispatcher through
`Kernel\Container\EventDispatcherRegistrar::register()`, which is idempotent
and refuses a second dispatcher. The `event_dispatcher` service answers the
Component, Contracts and PSR-14 interfaces, `#[AsEventListener]` and
`EventSubscriberInterface` are autoconfigured, and the kernel event aliases
apply. Listener order and priorities are Symfony's. There is no framework
event dispatcher contract. `Kernel\Contract\HostKernelInterface::dispatch(object
$event, ?string $eventName = null): object` has Symfony's signature; a host
implements it with `EventDispatcherRegistrar::resolve($container)`, which
fails loudly, naming the registrar, when the dispatcher is missing.

A chain of events stops at 16, one inside another, for whoever dispatches
through the three interfaces, `EventDispatcherRegistrar::resolve()` or a model:
the next event is not delivered, `dispatch()` returns it, and a warning goes to
the log. `HookManager` does the same for hooks. The `event_dispatcher` service
is Symfony's class, with no limit.

### Hooks

`Kernel\Contract\HookManagerInterface` keeps WordPress's grammar: a lower
priority runs first, the default is 10, callbacks of one priority run in
registration order, every callback runs (nothing stops the chain), and an
identical callable registered twice runs twice. Filters thread a value; actions
return nothing. `Kernel\Contract\HostEventBridgeInterface` is a contract for
adapters; the framework ships no implementation. See
[Events × hooks × host bridge](docs/events-hooks-host-bridge.md).

## Facades

`Kernel\Facade\AbstractFacade` follows Laravel's
`Illuminate\Support\Facades\Facade`. It forwards static calls to the
service its `getFacadeAccessor()` names, resolved from the container of its
slot.

- A method the service does not declare as public (missing, protected or
  private) is handed to the service's `__call()` when it has one; otherwise
  the call throws a `BadMethodCallException`, never a visibility `Error`.
- The resolved instance is cached per facade class. A facade opts out by
  redeclaring `protected static bool $cached = false;`, as in Laravel; there
  is no global switch.
- `swap($instance)` works as Laravel's: the facade returns the instance, and
  when the slot has a container every later resolution of the accessor id
  returns it too (an access by id, a host entry, a service locator entry, a
  service built after the swap that receives the accessor). An object built
  before the swap keeps the instance it received. A shared service first
  built while the swap is active keeps the swapped instance for the life of
  the container. A swap of an accessor that is not registered is a
  `LogicException`, and an instance that is not of the accessor's class or
  interface is an `InvalidArgumentException`. With no container in the slot,
  `swap()` only fills the facade.
- `clearResolvedInstance(?string $name = null)` drops the cached instance and
  the swap of that accessor (the facade's own when `$name` is null): the
  accessor returns the original from then on, but consumers built meanwhile
  keep what they received. `clearResolvedInstances()` does the same for every
  accessor the slot resolved or swapped.
- `Kernel\Facade\FacadeSwapPass` makes the accessors swappable: register it
  with `FacadeSwapPass::register($builder, $facades)` on every
  `ContainerBuilder` that backs facades, before the compile.
  `KernelPasses::register()` does it; `ContainerFactory::build()` passes the
  facades discovery found and `HookFacade` when a hook manager is bound, and a
  host that builds its own container calls `KernelPasses::register()` too. The accessors are the facades given to it and
  the definitions tagged `middag.facade_accessor`. An accessor that is a
  definition moves, with its tags, to the private id
  `.middag.facade.inner.<id>`, and the accessor id becomes an alias to it,
  decorated by the swap. A synthetic accessor fails the compile. The pass
  makes nothing public: `register()` also adds
  `Kernel\Container\HostVisibilityPass`, which publishes the accessors and
  the ids tagged `middag.host_entry`. In `TYPE_BEFORE_OPTIMIZATION` the order
  is module passes (0), `FacadeSwapPass` (-8), `HostVisibilityPass` (-16),
  then the services resetter (-32); a pass after `FacadeSwapPass` reads an
  accessor with `findDefinition()`.
- A consumer collected by tag (an iterator or a locator of a tag) is not
  reached by a swap: only the accessor id is.
- `Container::reset()` drops the swaps of that container. Whoever calls it
  also calls `clearResolvedInstances()` on each slot bound to it;
  `ContainerFactory::reset()` does both.
- The container and the instance cache are kept per slot, keyed by
  `facadeSlot()`. The default slot is `AbstractFacade::class`. A plugin with
  its own kernel declares an abstract facade base whose `facadeSlot()` returns
  its own class, calls `PluginFacade::setFacadeContainer($container)` at
  boot, and moves `HookFacade` into its slot with
  `final class PluginHookFacade extends HookFacade { protected static function facadeSlot(): string { return PluginFacade::class; } }`.
  `clearResolvedInstances()` followed by `setFacadeContainer(null)` resets a
  slot.
- `AbstractFacade::slotOf(string $facadeClass): string` returns the slot of a
  facade class and throws `InvalidArgumentException` for a class outside the
  facade hierarchy.
- `ContainerFactory::build(..., ?string $facadeBase = null)` takes the
  plugin's facade base: `build()` binds and `reset()` clears that slot, never
  the default one. With a base, a facade class that reaches the compile on
  another slot, the default one (`HookFacade` without a subclass included) or
  another plugin's, is refused with a `LogicException` at the compile that
  names both slots, and a base whose slot is not the base itself (one that
  inherits another plugin's slot included) is refused too. Null is the
  default slot, for the standalone runtime only. With a base, `build()` sets
  the parameter `middag.facade_base`, and `FacadeSwapPass` makes the slot
  check.
- `FacadeSwapPass::FACADE_BASE_PARAMETER` (`middag.facade_base`) names the
  plugin's facade base. When the parameter is set, `FacadeSwapPass` refuses
  at the compile, with a `LogicException` that names both slots, every
  facade class given to it whose slot is not that base. The value must be an
  existing class that extends `AbstractFacade` and whose `facadeSlot()`
  returns the class itself; any other value is refused at the compile with a
  `LogicException` that names the parameter. The host that builds its own
  builder sets the parameter. Without it, no slot is checked.
- `FrameworkDefaults::register(ContainerBuilder $container, array $facadeClasses = [], bool $defaultSlot = true): array`
  binds `HookManager` to `HookManagerInterface` for every host when the id
  is not already bound (FW-007), and omits `HookFacade` when
  `$facadeClasses` holds a subclass of it, or when `$defaultSlot` is false
  and the hook manager is the one it bound: a plugin with its own facade
  base is not made to declare a hook facade by the default binding.
  `ContainerFactory::build()` passes `$defaultSlot` from its facade base.
- `setFacadeContainer()` on a slot that already holds another container
  replaces it and logs a warning, naming the slot and both container
  classes, through the `Psr\Log\LoggerInterface` of the new container and
  that of the previous one, or PHP's error log for one that has none; the
  warning never throws, even when the logger fails. Before the
  new container is stored, the slot's cached and swapped instances are
  cleared, as by `clearResolvedInstances()`, so none of the previous container
  leaks. This differs from Laravel's `Facade::setFacadeApplication()`, which
  keeps them because a Laravel process has one application; here several
  kernels can share a process. Setting the same container again, or null,
  logs and clears nothing. Any facade accessor can be swapped: there is no
  list of protected services, as in Laravel.

## Bus and scheduler

The bus is Symfony Messenger and the scheduler is Symfony Scheduler, assembled by
definitions that mirror FrameworkBundle (`MessengerConfigurator`,
`MessengerOptions`). Handlers use `#[AsMessageHandler]`;
recurring work uses `#[RecurringCommand]`, which `RecurringCommandCatalog`
exposes to a host. The worker is Symfony's `Worker`, built by `WorkerFactory`
with the official listeners. A transport that is not synchronous needs a failure
transport, or the compile fails. The decisions and their tests are in
`docs/decisions/FW-008-command-bus-async-job-model.md`.

An extension of the messenger layer uses only two seams, the official ones of
Symfony, and `2.0.0` promises exactly these two:

1. **Transport options from the configuration.** The options declared for a
   transport (`TransportOptions::$options`, the equivalent of
   `framework.messenger.transports.<name>.options`) reach the transport factory
   unchanged, plus `transport_name`, which carries the transport's name unless
   the options already set it.
2. **`messenger.transport_factory` is a decoratable service id.** Its contract
   is Symfony's `TransportFactoryInterface`, and it dispatches each creation to
   the services tagged `messenger.transport_factory`, by `supports()`. A
   decorator of the id wraps the whole chain and sees every transport the
   container builds, whatever factory serves it.

The transport ids `messenger.transport.<name>` are `@api`; the layout of their
built definitions (the factory reference and the order of the arguments) is not
part of the contract and may change in a `2.x` MINOR. Code that rewrites those
arguments after `MessengerConfigurator::configure()` declares options in
`TransportOptions` or decorates the factory instead. The contract tests are in
`tests/Bus/MessengerSeamsContractTest.php`; the how-to is in `docs/worker.md`.

## Infrastructure ports

Each port is a Symfony contract; the decisions and their tests are in
`docs/decisions/FW-023-infrastructure-services-on-symfony-contracts.md`.

- **HTTP client:** `Symfony\Contracts\HttpClient\HttpClientInterface`, from
  `HttpClientFactory::create()` (guarded, see Security defaults #11);
  `createPsr18()` gives a PSR-18 client. Retries are a `RetryableHttpClient`
  that runs through the guard, and a destination the guard refuses is not retried.
  They are off until a strategy is given. Then a request is sent at most 3 times,
  a write only with the header `Idempotency-Key` of its own, and a wait that does
  not fit in what is left of the call, or in 30 seconds, gives the answer that
  arrived.
  Every call has a limit of time and of size: 30 seconds in total, with its
  redirects and retries, and 10 MB. A call or a client says its own with
  `max_duration` (the total), `timeout` (the silence it accepts, and then no total
  cuts it) and `extra.max_bytes`. When a write left and no answer came, or the
  answer sent it to another origin,
  `UnknownOutcomeException::isCauseOf($failure)` is true: nobody knows whether the
  other system did it.
- **Mail:** Symfony's `MailerInterface` and `Email`, over `null://null` by
  default, which drops each message and leaves one warning in the log. When
  recipients are refused, `Mail\RefusedRecipientsException` names them. A host
  transport extends `AbstractHostTransport`.
- **Cache:** PSR-16 and `Symfony\Contracts\Cache\CacheInterface` over the bound
  pool, a filesystem one by default (in memory only in the `test`
  environment). After a failure the pool is not asked for 30 seconds
  (`CacheBindings::DEFAULT_FAILURE_PAUSE`, or the container parameter
  `CacheBindings::FAILURE_PAUSE_PARAMETER`), by any process of the server, and
  counts as empty. Inside a
  transaction the pool is neither read nor written, and an entry is cleared
  after the commit; a host turns that on by binding `AfterCommitQueue` as a
  service under its class name. The service `cache.app` is the pool as it was
  bound, with neither.
- **Translation:** Symfony's `TranslatorInterface`, plus
  `TranslationProbeInterface::has()`.
- **HMAC:** `SignatureVerifierInterface::verify()` and `verifyFresh()`, whose
  timestamp must be part of the signed payload. An empty secret never verifies,
  and the secret is a `#[\SensitiveParameter]`.

Host adapters run the conformance kits `HttpClientDecoratorConformanceTestCase`,
`MailTransportConformanceTestCase`, `CacheAdapterConformanceTestCase` and
`TranslatorConformanceTestCase`, and for the bus `HostReceiverConformanceTestCase`
and `HostTaskFailureSemanticsConformanceTestCase`.

## In-memory transport

The framework has no transport of its own: `in-memory://` is Symfony
Messenger's `InMemoryTransport`, unchanged. Its service carries the
`kernel.reset` tag, so in a worker `ResetServicesListener` empties it after
each message: a retry sent back to an in-memory transport does not survive the
reset. Use a persistent transport (for example `doctrine://default`) where a
retry has to run.

## Password hashing

The port is Symfony's `PasswordHasherInterface`, bound to
`Middag\Framework\Security\UnicodePasswordHasher`, which passes the work to Symfony's
`NativePasswordHasher`:

- `hash(string $plainPassword): string`,
  `verify(string $hashedPassword, string $plainPassword): bool` (the stored
  hash first) and `needsRehash(string $hashedPassword): bool`.
- The text is put in Unicode NFC before the hash is made and before it is checked, so the
  same letter typed in two keyboards is the same password. What only looks alike stays
  different. Bytes that are not valid UTF-8 go on as they came.
- `verify()` tries the text as it was typed too, for a hash made without NFC, here or in
  another system. A wrong password costs two slow checks when the text is not in NFC: who
  limits attempts counts on two.
- `rehash(string $hashedPassword, string $plainPassword): ?string` answers the hash to keep
  instead of the old one, when the cost changed or when only the text as it was typed
  opened it. `null` means that there is nothing to keep, **also when the password is
  wrong**: only `verify()` answers if the person may enter.
- A plaintext over 4096 bytes, counted after NFC, is refused by `hash()` with an
  `InvalidPasswordException`, and `verify()` returns false for it.
- With bcrypt, a password over 72 bytes or with a NUL byte is pre-hashed, so
  no byte of it is ignored.
- A hash made by the framework's former hasher (plain bcrypt) for a password
  over 72 bytes no longer verifies: the user resets the password. Shorter
  passwords verify as before.
- An application that binds its own `PasswordHasherInterface` receives its own, and
  `UnicodePasswordHasher` is not a service then: NFC is the work of that hasher. To have
  the two, wrap it. A container with two hashers does not compile.

Both `verify()` parameters are strings, so pass them by name to make the
order explicit:

```php
if (!$hasher->verify(hashedPassword: $storedHash, plainPassword: $password)) {
    // refuse
}

$new = $hasher->rehash(hashedPassword: $storedHash, plainPassword: $password);

if ($new !== null) {
    // UPDATE ... SET hash = $new WHERE id = ... AND hash = $storedHash
}
```

The old hash goes in the `WHERE`: without it, a sign-in at the same time as a change of
password puts the old password back. For a person that does not exist, check a false hash
through this same service, with the same cost, so the time does not say who exists.

To wrap a hasher of your own, always write the argument:

```php
$services->set(MyHasher::class);
$services->set(UnicodePasswordHasher::class)->args([service(MyHasher::class)]);
$services->alias(PasswordHasherInterface::class, UnicodePasswordHasher::class);
```

## Depending on the framework safely

- Depend only on `@api` types.
- From `2.0.0`, require the framework with `^2.0`, or with the MINOR whose
  features you use. Only the MAJOR is shared across the libraries.
- The dependency direction only ever points downward: the framework never
  imports the proprietary layer, and OSS adapters never import the
  proprietary core namespace.
