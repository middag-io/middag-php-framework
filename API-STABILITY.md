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

If a type has neither annotation, treat it as `@internal`.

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
  validators belong to `middag-io/core`. Legacy/speculative
  `abstract_service`, faker helpers and generic validator packages are not
  supported framework API.

If you need behaviour exposed only by an `@internal` symbol, open an issue to
have it promoted rather than reaching in. Promoting a symbol to `@api` is an
additive change that ships in a MINOR.

## Process-wide state

The framework keeps process-wide static state: the facade container, the Inertia configuration, the Model resolvers and the host identity (`HostContext`). Two consumers that share one PHP process therefore share these slots. Isolation between them requires each to ship its own namespaced (scoped) copy of the framework.

## Lifecycle

- **`2.0.0` is the first supported release.** Support starts there.
- **The `1.x` line is pre-stable and unsupported.** It carries no
  compatibility promise, no deprecation cycle, no backports and no security
  fixes. A breaking change may ship in a `1.x` minor.
- **The cut to `2.0.0` is clean.** There is no supported upgrade path from
  `1.x` or from the release candidates. [`UPGRADING.md`](UPGRADING.md) starts
  at `2.0.0`. The `CHANGELOG` continues across the cut.

## Versioning from `2.0.0`

From `2.0.0`, the open-source `middag-php-*` libraries (`ui`, `framework`, `moodle`, `wordpress` and the `demo-standalone` example) share the MAJOR version. MINOR and PATCH releases are per library. Each library requires its siblings with `^2.N`, where `N` is the lowest MINOR it needs, so Composer installs a compatible set. When a framework release is known to break an older adapter release, the framework declares a Composer `conflict` entry for that adapter range; that is the mechanism for the reverse direction of `^2.N`. Require each package you import with `^2.0`, or with the MINOR whose features you use.

| Part | May carry |
|---|---|
| PATCH | Fixes only, per library. Never a change to the `@api` surface. |
| MINOR | Additive `@api` changes (new contracts, promoted symbols, a new optional parameter on a `final` class). Never a break for a caller; see [Extending](#extending) for implementers and subclasses. |
| MAJOR | Breaking `@api` changes, following [Deprecation](#deprecation). |

A PATCH carries fixes only. A MINOR carries additive `@api` changes. A MAJOR carries breaking `@api` changes, following [Deprecation](#deprecation).

### Extending

- **Using never breaks in a MINOR.** Calling, instantiating, type-hinting and catching an `@api` type keep working across MINOR and PATCH releases.
- **Implementing and extending bind both sides.** For an `@api` interface, or an `@api` class that is not `final`, a new method or a new parameter on an overridable method (even an optional one) is a **MAJOR** change. A new optional parameter is a MINOR change only on a `final` class, its constructor included.
- **Concrete classes are `final` by default.** The classes open to extension are the named extension points, and they carry the full promise above: the abstract base classes, `Http\DefaultExceptionRenderer`, the `Exception\Middag*Exception` hierarchy, `Database\MysqlSqlDialect` and `Database\Schema\MysqlMigrationRunner`. `Shared\Util\Debug` and `Shared\Util\Environment` are not `final`, but they are not extension points and carry no promise for a subclass: the adapters call them directly.
- **Adapter wrappers are a second tier.** In the adapters (`middag-io/moodle`, `middag-io/wordpress`), the classes that wrap a host API are not extension points: they are not for subclassing, and their signatures may change in a MINOR when the host changes. Each adapter names its own extension points in its `API-STABILITY.md`.
- **Parameter names.** Parameter names of `@api` methods are part of the contract: callers may pass named arguments, so renaming a parameter is a breaking change.

### The family rule

Only the MAJOR is shared across the libraries. A platform floor (the lowest PHP version or the lowest Symfony line) rises only in a MAJOR. Support for a new PHP version or a new Symfony LTS line is added in a MINOR.

The next MAJOR (`3.0`) raises the Symfony floor to the next Symfony LTS line once it is released, and drops the PHP versions that no longer receive security support.

### Enum evolution

Not every `@api` enum can grow in a MINOR. It depends on what code does with a value it does not know. This mirrors the policy of
[`middag-io/ui`](https://github.com/middag-io/middag-php-ui/blob/main/API-STABILITY.md).

- **Control enums** drive behavior or are matched exhaustively, and the framework rejects an unknown value instead of guessing. Adding a value to one is a **MAJOR** change. The framework's control enums are `Logging\Enum\LogLevel` (the PSR-3 level set), `Security\Enum\SignatureEncoding`, `Shared\Enum\DebugMode` and `Shared\Enum\Operator` (compiled to SQL; an unknown operator is refused).
- **Open enums** reach a consumer that falls back to a safe default for a value it does not know. Adding a value to one is a **MINOR** change. The framework's open enum is `Database\Enum\Capability`: every implementer of `ConnectionAdapterInterface` answers `false` for a case it does not know. A new open enum must say so in its docblock.
- **Removing or renaming a value** of any enum is always a **MAJOR** change.

## Deprecation

A removal or incompatible change of an `@api` element ships only in a MAJOR. Where possible it is announced first in a MINOR of the current MAJOR: the element carries `@deprecated` naming its replacement, the changelog lists it, and code that still runs emits an `E_USER_DEPRECATED` notice where PHP can raise one. A change that cannot be deprecated in place, such as a new abstract method on an interface or a changed signature, ships in a MAJOR with an entry in `UPGRADING.md`.

## Support and dependency policy

These rules restate the normative [Versioning and compatibility](https://docs.middag.dev/libraries/reference/versioning-and-compatibility) and [Platform](https://docs.middag.dev/libraries/reference/platform) pages; where they differ, the hub pages win.

- **Support follows upstream.** Symfony support follows upstream: a Symfony line is supported while Symfony maintains it. The Symfony range does not narrow within `2.x`: a Symfony 8.x minor line that Symfony no longer maintains stays installable from the range, but it is unsupported and CI does not run it.
- **Dependency floors.** A platform floor (the lowest PHP version or the lowest Symfony line) rises only in a MAJOR. Support for a new PHP version or a new Symfony LTS line is added in a MINOR, once CI runs it. Any other dependency floor (the lowest version a library accepts of a dependency, sibling libraries included) rises only in a MINOR of that library, never in a PATCH.
- **Symfony types in `@api` signatures** (`Request`, `Response`, the routing and messenger types) are part of the contract within the declared Symfony range (`^7.4 || ^8.1`).

## Support

Fixes go to the latest MINOR of the current MAJOR, as PATCH releases. When the next MAJOR ships, the last MINOR of the previous MAJOR receives critical and high severity security fixes only, from an `N.x` branch opened at the cut, for 6 months or until the end of life of the PHP or host version that motivated the new MAJOR, whichever comes first. Releases before `2.0.0` are unsupported.

## Releases and contributing

Releases are cut by release-please from Conventional Commits. The contributor rules, the version check included, are in [`CONTRIBUTING.md`](CONTRIBUTING.md).

## The public surface

Every type tagged `@api` in `src/`, by concern. `tests/Tooling/ApiStabilityListTest.php` fails when this list and the tags in `src/` differ.

### Bus

- `Middag\Framework\Bus\Attribute\AsCommandHandler`
- `Middag\Framework\Bus\Attribute\Schedule`
- `Middag\Framework\Bus\Command\AbstractCommand`
- `Middag\Framework\Bus\Command\AttributeHandlersLocator`
- `Middag\Framework\Bus\Command\CommandSerializer`
- `Middag\Framework\Bus\Command\CommandWorker`
- `Middag\Framework\Bus\Command\ConventionHandlersLocator`
- `Middag\Framework\Bus\Command\WorkerHeartbeatInterface`
- `Middag\Framework\Bus\Command\WorkerLimits`
- `Middag\Framework\Bus\Context\UserContextStamp`
- `Middag\Framework\Bus\Contract\CommandInterface`
- `Middag\Framework\Bus\Contract\MessageBusInterface`
- `Middag\Framework\Bus\Contract\ScheduleReaderInterface`
- `Middag\Framework\Bus\Contract\TransportInterface`
- `Middag\Framework\Bus\Contract\UserContextResolverInterface`
- `Middag\Framework\Bus\MessageBusFactory`
- `Middag\Framework\Bus\Middleware\ProfilingMiddleware`
- `Middag\Framework\Bus\NullUserContextResolver`
- `Middag\Framework\Bus\Retry\AttemptStamp`
- `Middag\Framework\Bus\Retry\AttemptStoreInterface`
- `Middag\Framework\Bus\Retry\AttemptableInterface`
- `Middag\Framework\Bus\Retry\MultiplierRetryPolicy`
- `Middag\Framework\Bus\Retry\RetryPolicyInterface`
- `Middag\Framework\Bus\Schedule\CronFieldMatcher`
- `Middag\Framework\Bus\Schedule\ScheduleReader`
- `Middag\Framework\Bus\Schedule\ScheduleRunner`
- `Middag\Framework\Bus\Transport\DoctrineTransportFactory`
- `Middag\Framework\Bus\Transport\InMemoryTransport`
- `Middag\Framework\Bus\Transport\MiddagDoctrineTransport`
- `Middag\Framework\Bus\Transport\TransportLocator`

### Database

- `Middag\Framework\Database\Attribute\Column`
- `Middag\Framework\Database\Attribute\Index`
- `Middag\Framework\Database\Attribute\Key`
- `Middag\Framework\Database\Attribute\Table`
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

- `Middag\Framework\Exception\MiddagAuthenticationException`
- `Middag\Framework\Exception\MiddagAuthorizationException`
- `Middag\Framework\Exception\MiddagDomainException`
- `Middag\Framework\Exception\MiddagException`
- `Middag\Framework\Exception\MiddagInfrastructureException`
- `Middag\Framework\Exception\MiddagLifecycleViolationException`
- `Middag\Framework\Exception\MiddagNotFoundException`
- `Middag\Framework\Exception\MiddagPersistenceException`
- `Middag\Framework\Exception\MiddagValidationException`

### Filesystem

- `Middag\Framework\Filesystem\Contract\FilesystemInterface`
- `Middag\Framework\Filesystem\LocalFilesystem`

### Form

- `Middag\Framework\Form\AbstractForm`
- `Middag\Framework\Form\Attribute\Field`
- `Middag\Framework\Form\Contract\EntitySourceInterface`
- `Middag\Framework\Form\Contract\FormValidatorInterface`
- `Middag\Framework\Form\EntitySourceRegistry`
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
- `Middag\Framework\Form\FieldFactory`
- `Middag\Framework\Form\Renderer\RendererRegistry`
- `Middag\Framework\Form\Schema\FieldSchemaReader`

### Http

- `Middag\Framework\Http\Attribute\Auth`
- `Middag\Framework\Http\Attribute\Cors`
- `Middag\Framework\Http\Attribute\Middleware`
- `Middag\Framework\Http\Auth\CapabilityReference`
- `Middag\Framework\Http\Auth\CapabilityRequirement`
- `Middag\Framework\Http\Auth\DeclarationScope`
- `Middag\Framework\Http\Auth\RequirementScope`
- `Middag\Framework\Http\Auth\SessionAuthenticator`
- `Middag\Framework\Http\Auth\SessionUserContextResolver`
- `Middag\Framework\Http\Contract\AuthenticatorInterface`
- `Middag\Framework\Http\Contract\AuthorizationAwareInterface`
- `Middag\Framework\Http\Contract\CapabilityDefinitionInterface`
- `Middag\Framework\Http\Contract\CapabilityRequirementAwareInterface`
- `Middag\Framework\Http\Contract\ContainerAwareInterface`
- `Middag\Framework\Http\Contract\ControllerInterface`
- `Middag\Framework\Http\Contract\DeferrableInterface`
- `Middag\Framework\Http\Contract\ExceptionRendererInterface`
- `Middag\Framework\Http\Contract\FormRequestInterface`
- `Middag\Framework\Http\Contract\IgnoreFirstLoadInterface`
- `Middag\Framework\Http\Contract\MergeableInterface`
- `Middag\Framework\Http\Contract\PublicRouteAwareInterface`
- `Middag\Framework\Http\Contract\RequestHandlingInterface`
- `Middag\Framework\Http\Contract\ResponseEmitterInterface`
- `Middag\Framework\Http\Contract\RouteLoaderInterface`
- `Middag\Framework\Http\Contract\RetryPolicyInterface`
- `Middag\Framework\Http\Contract\RouteMiddlewareInterface`
- `Middag\Framework\Http\Contract\SessionInterface`
- `Middag\Framework\Http\Controller\AbstractApiController`
- `Middag\Framework\Http\Controller\AbstractController`
- `Middag\Framework\Http\Controller\ApiResponses`
- `Middag\Framework\Http\DefaultExceptionRenderer`
- `Middag\Framework\Http\FatalErrorHandler`
- `Middag\Framework\Http\HttpClientFactory`
- `Middag\Framework\Http\HttpKernelFactory`
- `Middag\Framework\Http\Inertia\DeferProp`
- `Middag\Framework\Http\Inertia\InertiaAdapter`
- `Middag\Framework\Http\Inertia\InertiaFactory`
- `Middag\Framework\Http\Inertia\InertiaManager`
- `Middag\Framework\Http\Inertia\InertiaResponse`
- `Middag\Framework\Http\Inertia\InertiaVersionManager`
- `Middag\Framework\Http\Inertia\MergeProp`
- `Middag\Framework\Http\Inertia\OptionalProp`
- `Middag\Framework\Http\Middleware\AbstractRouteMiddleware`
- `Middag\Framework\Http\Middleware\MiddlewareDispatcher`
- `Middag\Framework\Http\Middleware\ShareFlashMiddleware`
- `Middag\Framework\Http\Middleware\StartSessionMiddleware`
- `Middag\Framework\Http\Middleware\VerifyCsrfMiddleware`
- `Middag\Framework\Http\Request\AbstractFormRequest`
- `Middag\Framework\Http\Request\ExpectsJson`
- `Middag\Framework\Http\Retry\RetryPolicy`
- `Middag\Framework\Http\Routing\ActionAttributeReader`
- `Middag\Framework\Http\Routing\RouteEnvironment`
- `Middag\Framework\Http\Routing\RouteLoader`
- `Middag\Framework\Http\Routing\RouteMiddlewareStack`
- `Middag\Framework\Http\SapiResponseEmitter`
- `Middag\Framework\Http\Security\CsrfTokenManager`
- `Middag\Framework\Http\Session\ArraySession`
- `Middag\Framework\Http\Session\FlashBag`
- `Middag\Framework\Http\Session\NativeSession`
- `Middag\Framework\Http\StandaloneKernel`
- `Middag\Framework\Http\ArgumentResolver\FormRequestValueResolver`
- `Middag\Framework\Http\ArgumentResolver\FormValueResolver`
- `Middag\Framework\Http\ArgumentResolver\InertiaValueResolver`
- `Middag\Framework\Http\ArgumentResolver\RouteScalarValueResolver`
- `Middag\Framework\Http\ArgumentResolver\UnresolvableClosureArgumentValueResolver`
- `Middag\Framework\Http\EventListener\ControllerLifecycleListener`
- `Middag\Framework\Http\EventListener\ControllerResultListener`
- `Middag\Framework\Http\EventListener\CorsListener`
- `Middag\Framework\Http\EventListener\DebugMarkListener`
- `Middag\Framework\Http\EventListener\ExceptionRenderListener`
- `Middag\Framework\Http\EventListener\InertiaResponseListener`
- `Middag\Framework\Http\EventListener\RefuseController`
- `Middag\Framework\Http\EventListener\RouteAccessListener`
- `Middag\Framework\Http\EventListener\RouteMiddlewareListener`
- `Middag\Framework\Http\EventListener\ValidationFailedListener`
- `Middag\Framework\Http\EventListener\WrappedExceptionUnwrapListener`
- `Middag\Framework\Http\Psr15\Psr15RequestHandler`

### Kernel

- `Middag\Framework\Kernel\Bootstrap\BootIsolateFailurePolicy`
- `Middag\Framework\Kernel\Bootstrap\EnvConfigResolver`
- `Middag\Framework\Kernel\Bootstrap\NullMaintenanceGate`
- `Middag\Framework\Kernel\ContainerFactory`
- `Middag\Framework\Kernel\Contract\BootFailurePolicyInterface`
- `Middag\Framework\Kernel\Contract\BootstrapInterface`
- `Middag\Framework\Kernel\Contract\ComponentNameResolverInterface`
- `Middag\Framework\Kernel\Contract\ConfigResolverInterface`
- `Middag\Framework\Kernel\Contract\FacadeInterface`
- `Middag\Framework\Kernel\Container\EventDispatcherRegistrar`
- `Middag\Framework\Kernel\Container\HostVisibilityPass`
- `Middag\Framework\Kernel\Container\KernelPasses`
- `Middag\Framework\Kernel\Contract\FacadeLoaderInterface`
- `Middag\Framework\Kernel\Contract\FailedModuleRegistryInterface`
- `Middag\Framework\Kernel\Contract\HookManagerInterface`
- `Middag\Framework\Kernel\Contract\HookRegisterInterface`
- `Middag\Framework\Kernel\Contract\HookfileLoaderInterface`
- `Middag\Framework\Kernel\Contract\HostComponentContextInterface`
- `Middag\Framework\Kernel\Contract\HostEventBridgeInterface`
- `Middag\Framework\Kernel\Contract\KernelInterface`
- `Middag\Framework\Kernel\Contract\LoaderFailurePolicyInterface`
- `Middag\Framework\Kernel\Contract\LoaderInterface`
- `Middag\Framework\Kernel\Contract\MaintenanceGateInterface`
- `Middag\Framework\Kernel\Contract\ModuleInterface`
- `Middag\Framework\Kernel\Contract\ModuleLoaderInterface`
- `Middag\Framework\Kernel\Contract\ServiceLoaderInterface`
- `Middag\Framework\Kernel\Facade\AbstractFacade`
- `Middag\Framework\Kernel\Facade\FacadeSwapPass`
- `Middag\Framework\Kernel\Facade\HookFacade`
- `Middag\Framework\Kernel\FrameworkDefaults`
- `Middag\Framework\Kernel\HostContext`
- `Middag\Framework\Kernel\Loader\HookfileLoader`
- `Middag\Framework\Kernel\Manager\HookManager`
- `Middag\Framework\Kernel\Module\AbstractModule`
- `Middag\Framework\Kernel\ServiceDiscovery`
- `Middag\Framework\Kernel\ShutdownCleanup`

### Logging

- `Middag\Framework\Logging\Attribute\LogChannel`
- `Middag\Framework\Logging\CleanLogsCommand`
- `Middag\Framework\Logging\Contract\ActorResolverInterface`
- `Middag\Framework\Logging\Contract\OriginResolverInterface`
- `Middag\Framework\Logging\Contract\SecretRedactorInterface`
- `Middag\Framework\Logging\Enum\LogLevel`
- `Middag\Framework\Logging\ErrorLogFallbackLogger`
- `Middag\Framework\Logging\FailSafeLogger`
- `Middag\Framework\Logging\Formatter\MiddagLineFormatter`
- `Middag\Framework\Logging\Handler\RotatingStreamHandler`
- `Middag\Framework\Logging\LoggerFactory`
- `Middag\Framework\Logging\NullActorResolver`
- `Middag\Framework\Logging\NullOriginResolver`
- `Middag\Framework\Logging\Processor\ActorOriginProcessor`
- `Middag\Framework\Logging\Processor\RedactionProcessor`
- `Middag\Framework\Logging\RedactingLogger`
- `Middag\Framework\Logging\Redactor\DefaultSecretRedactor`

### Mail

- `Middag\Framework\Mail\Address`
- `Middag\Framework\Mail\Attachment`
- `Middag\Framework\Mail\Contract\MailerInterface`
- `Middag\Framework\Mail\Mail`
- `Middag\Framework\Mail\NullMailer`

### Observability

- `Middag\Framework\Observability\Contract\ErrorReporterInterface`
- `Middag\Framework\Observability\Contract\ProfileCollectorInterface`
- `Middag\Framework\Observability\NullErrorReporter`
- `Middag\Framework\Observability\ProfileCollector`
- `Middag\Framework\Observability\SentryErrorReporter`

### Persistence

- `Middag\Framework\Persistence\Attribute\EntityType`
- `Middag\Framework\Persistence\Contract\CastInterface`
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
- `Middag\Framework\Persistence\Loader\EntityTypeRegistrar`
- `Middag\Framework\Persistence\Mapper\AbstractMapper`
- `Middag\Framework\Persistence\Model`
- `Middag\Framework\Persistence\ModelQuery`
- `Middag\Framework\Persistence\Query\Expression`
- `Middag\Framework\Persistence\Query\Page`
- `Middag\Framework\Persistence\Query\QueryBuilder`
- `Middag\Framework\Persistence\Query\RelationRef`
- `Middag\Framework\Persistence\Relation\BelongsTo`
- `Middag\Framework\Persistence\Relation\BelongsToMany`
- `Middag\Framework\Persistence\Relation\HasMany`
- `Middag\Framework\Persistence\Relation\HasOne`
- `Middag\Framework\Persistence\Relation\Relation`
- `Middag\Framework\Persistence\Repository\AbstractRepository`
- `Middag\Framework\Persistence\SingleConnectionResolver`

### Runtime

- `Middag\Framework\Runtime\ServiceMap`
- `Middag\Framework\Runtime\StandaloneRuntime`

### Security

- `Middag\Framework\Security\Contract\PasswordHasherInterface`
- `Middag\Framework\Security\Contract\SignatureVerifierInterface`
- `Middag\Framework\Security\Enum\SignatureEncoding`
- `Middag\Framework\Security\HmacSignatureVerifier`
- `Middag\Framework\Security\NativePasswordHasher`

### Shared

- `Middag\Framework\Shared\Attribute\TrustedOutput`
- `Middag\Framework\Shared\Contract\DtoInterface`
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

### Translation

- `Middag\Framework\Translation\Contract\TranslatorInterface`
- `Middag\Framework\Translation\FallbackTranslator`
- `Middag\Framework\Translation\Resolver\ViolationKeyMap`
- `Middag\Framework\Translation\TranslatableMessage`

`TranslatorInterface::has()` returns true only when the host holds a string
for the key distinct from the key itself; an implementation that cannot tell
returns false, and callers fall back to their default message.

## Host-neutral bridge contracts

These `@api` contracts are the host-neutral seams that downstream code binds
to. They follow the same versioning rules as the rest of the `@api` surface.

| Contract | Role |
|---|---|
| `Middag\Framework\Kernel\Contract\HostComponentContextInterface` | Neutral runtime context a host exposes to the adapters (component name, asset version, base path); the bridge between adapters, received by injection. `HostContext` is only a slot where the bootstrap may also store it, and no library reads that slot. |
| `Middag\Framework\Kernel\Contract\HostEventBridgeInterface` | Public OSS seam for synchronous, in-process broadcast of named host events. Adapters implement it over the host's native eventing. |
| `Middag\Framework\Kernel\Contract\ComponentNameResolverInterface` | Resolves the native component identifier (Moodle frankenstyle / WordPress plugin slug) that owns the running boot cycle. |

### Ports without an open-source implementation

Every port either has an open-source default in this package or is needed only by a host that provides it. These ports have no default here; the table says who fulfils each one.

| Port | Fulfilled by |
|---|---|
| `Kernel\Contract\BootstrapInterface` | The consumer; the Moodle and WordPress adapters and the standalone demo ship one each |
| `Kernel\Contract\KernelInterface` | The Moodle and WordPress adapters |
| `Kernel\Contract\ServiceLoaderInterface` | The proprietary core |
| `Kernel\Contract\ModuleLoaderInterface` | The proprietary core |
| `Kernel\Contract\FacadeLoaderInterface` | The Moodle adapter |
| `Kernel\Contract\LoaderFailurePolicyInterface` | The proprietary core |
| `Kernel\Contract\FailedModuleRegistryInterface` | The Moodle adapter (`middag-io/moodle`: `Runtime\Kernel` is the failed-module registry since `2.0.0-rc.5`, through `registerFailedModule()` and `failedModules`), the proprietary core and the standalone demo |
| `Kernel\Contract\ComponentNameResolverInterface` | The Moodle adapter |
| `Kernel\Contract\HostEventBridgeInterface` | The Moodle and WordPress adapters |
| `Database\Contract\TransactionManagerInterface` | The Moodle adapter |
| `Persistence\Contract\ConditionCompilerInterface` | The Moodle and WordPress adapters |

## Validation errors on the wire

The framework produces validation errors in the `middag-io/ui` shapes
(`FieldMessage`, `FormErrors`, `FormErrorBags`):

- `FormValidatorInterface::validate()` and `AbstractForm::errors()` map each
  field to one message or a list of messages. A message is a string or a
  structured `Middag\Ui\Form\FieldMessage` (or its serialized array). The
  default `FormValidator` emits `FieldMessage`s with the same key, domain and
  params as the request validation path.
- `FlashBag` has one writer and one reader for validation errors:
  `setErrors(FormErrors $errors, ?string $bag = null)` and
  `pullErrors(): FormErrors|FormErrorBags`. Errors queued under a bag name
  (the `X-Inertia-Error-Bag` header) read back as a `FormErrorBags` with that
  one bag; otherwise as a `FormErrors`. Nothing queued reads as an empty
  `FormErrors`.
- `ShareFlashMiddleware` shares what `pullErrors()` returns as the `errors`
  prop, which matches the ui `SharedProps` `errors` slot in both cases.
- The 422 body is the error envelope plus the field map:
  `{success: false, error: 'validation_failed', message, errors}`. Each field
  is keyed as below; this is the `middag-io/ui` shape, not RFC 9457 problem
  details nor Symfony's `violations` list.
- In the 422 body and in the flashed errors, a structured message is
  `{message, key, domain, params?}`; `params` is omitted when empty and is a
  JSON object when present.
- A field error is keyed by the snake_case name the client sent. A nested or
  indexed path is written in dot notation, segment by segment: a violation on
  `[tags][1]` or `items[0].streetName` is keyed `tags.1` or
  `items.0.street_name`.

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
  must check them the same way: a caller may pass keys it did not choose. `StandardSqlDialect` and
  `MysqlSqlDialect` check the column names given to `upsertClause()`.
- Identifiers are validated, not quoted. A column or table named after a
  reserved word (`order`, `group`, `user`...) is not usable as a plain
  string: write it through an `Expression` with the engine's own quoting.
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

## Route attributes

`RouteLoader` reads `#[Route]` with Symfony's `AttributeClassLoader`, so a
route is built as Symfony builds it, with two deliberate exceptions:

- A route with a `condition` throws a `LogicException` when it is loaded if
  `symfony/expression-language` is missing; Symfony throws only when a request
  reaches the matcher for that route.
- The kernel's `matchRequest()` keeps the kernel's own request context, so an
  explicit base path the host set is kept; Symfony rebuilds the context from
  the request.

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
- A condition needs `symfony/expression-language`, which the framework only
  suggests. Without it, loading a route that has a condition (its own or the
  class's) throws a `LogicException` with Symfony's message (it ends with
  `Try running "composer require symfony/expression-language".`) when the
  route loads, not when a request reaches it.

The `_controller` default is the array `[class, method]` (`[class,
'__invoke']` for an invokable class), and the routes are added to the given
`RouteCollection` with their priority and aliases. A loaded controller is
registered in a `ContainerBuilder` as autowired, autoconfigured and public,
unless the container already holds it. `loadRoutes()` with a null class loads
nothing and throws an `InvalidArgumentException` for a class that does not
exist or is abstract; `discoverRoutes()` skips abstract classes.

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

### Route changes from `2.0.0-rc.9`

Up to `2.0.0-rc.9`, `RouteLoader` read `#[Route]` itself and applied only
`path`, `name`, `requirements`, `defaults` and `methods` of the method, and the
path and name prefixes of the class. Reading through Symfony changes the
route set of existing controllers in these ways:

- **Empty path under a class prefix.** `#[Route('/api')]` on the class with
  `#[Route('')]` on a method is `/api`; it was `/api/`. `/api/` now answers a
  301 to `/api` for `GET` and `HEAD`, and 404 for other methods. Generate
  URLs by route name rather than writing them.
- **Invokable classes.** A class with `__invoke()` and a `#[Route]` only on
  the class now registers that route for `[class, '__invoke']`; it registered
  none.
- **Class-level arguments.** The class `#[Route]`'s `methods`, `host`,
  `schemes`, `requirements`, `defaults` and `condition` now apply to every
  route of the class, so a route that answered any method, host or scheme can
  now answer 405, 404 or a 301 to `https`.
- **Method arguments that were ignored.** `host`, `schemes`, `condition`,
  `options`, `utf8`, `priority`, `alias` and `env` now apply. A localized path
  registers one route per locale (`about.en`, `about.fr`) instead of the first
  path under the bare name. A route or class with `env` is skipped unless
  `RouteLoader` gets that environment (see [Route env](#route-env)); it was
  loaded everywhere.
- **Optional placeholders.** A method parameter with a default value makes its
  placeholder optional: `#[Route('/pages/{page}')]` on
  `pages(int $page = 1)` also matches `/pages`, which answered 404.
- **Repeated unnamed routes.** Several `#[Route]` without `name` on one method
  each register, as `<generated>`, `<generated>_1`, `<generated>_2`; the later
  ones replaced the earlier under one name, so only the last path was served.
- **Generated names.** A route without `name` still gets the lowercased class
  and method, and a method with a single route also gets the alias
  `Class::method`. `name: ''` is now the empty name, as in Symfony; it got
  the generated name. Omit `name` to get a generated one.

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

## Route arguments

A route parameter reaches an argument of the same name, for a controller
action and for a route closure (or any other callable route handler) alike,
as in Symfony's `ArgumentResolver`: a closure is never called with the matched
parameters spread by position, so a route default that is not a placeholder
(`_format`, `_locale`) does not shift its arguments, and it can take the
`Request` and container services as an action does. When the
argument is typed `int`, `float`, `bool` or `string`, the value is coerced as
Symfony's `RequestAttributeValueResolver` coerces it, that is as PHP would pass
it to the typed argument: `06` reaches an `int` as `6`. A value that cannot be
coerced (`abc` or an overflowing number for an `int`, `maybe` for a `bool`) is
a `NotFoundHttpException`, so the response is a 404 and the action does not
run. A `null` value reaches a nullable argument as `null`. The arguments of
a route closure are resolved inside its route middleware chain, so a
middleware that refuses the request answers before any argument is coerced.

The kernel keeps its own resolver chain and ports the rest of Symfony's
default value resolvers onto it:

- an argument typed with a backed enum gets the case whose backing value is
  the route value (`BackedEnumValueResolver`); a numeric string reaches an
  int-backed enum as it would reach an `int`;
- an argument typed `DateTimeInterface` (built as `DateTimeImmutable`),
  `DateTime`, `DateTimeImmutable` or a subclass gets the route value parsed as
  a date, a non-negative integer being a Unix timestamp
  (`DateTimeValueResolver`, without a clock); an empty value is `null` for a
  nullable argument and the current time otherwise;
- an argument typed with a Symfony uid class (`Uuid`, `Ulid` or a subclass)
  gets `fromString()` of the route value (`UidValueResolver`);
- a variadic argument whose name the route carries gets the route value
  spread, which must be an array (`VariadicValueResolver`); each value of a
  variadic typed `int`, `float`, `bool` or `string` is coerced as a single
  value is;
- an argument with no value gets its default, or `null` when it is typed and
  nullable and not variadic (`DefaultValueResolver`): an absent `?int $page`
  is `null`, and so is a nullable service the container does not have. An
  untyped argument is not nullable here, as in Symfony.

A route value that is no case of the enum, not a valid date or not a valid
uid is a `NotFoundHttpException` (404), as in Symfony. An argument that no
resolver can fill is still an error (a 500).

Symfony's value resolver attributes (`#[MapQueryParameter]`,
`#[MapQueryString]`, `#[MapRequestPayload]`, `#[MapUploadedFile]`,
`#[MapDateTime]`, any other `#[Map*]` of a Symfony package, and
`#[ValueResolver]`) are refused: an argument that carries one is a
`LogicException` (a 500), instead of the attribute being silently ignored.
Read the value from the `Request`, or use `#[ValidatedDto]` or a form request.

## Controller return values

A controller action or a route handler normally returns a Symfony `Response`.
The kernel also has a built-in `kernel.view` for JSON, the one place it
differs from Symfony's `HttpKernel`, which has no view without a listener:
an array, a `JsonSerializable` or any other object becomes a `JsonResponse`
(an object without `jsonSerialize()` is encoded through its public
properties, as `json_encode()` does). Anything else, `null` or a scalar
(`string`, `int`, `float`, `bool`), is a `LogicException`, so the response is
a 500: an action that forgot its `return` fails instead of answering 200 with
`{}`. The rule is the same with and without route middleware, for an action
and for a route closure.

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
  `FlashBag` (read by `flash()`, which throws a `LogicException` when no flash
  bag is subscribed, as Symfony's `addFlash()` without a session). A subclass extends the list with
  `array_merge(parent::getSubscribedServices(), [...])`. The helpers read only
  subscribed ids.
- `container()` is `final protected` and returns the container the helpers
  read. Without a container it throws a `LogicException` saying the controller
  was built outside the resolver and is not registered as a service
  subscriber. A host base inherits `container()` and does not redeclare it.
- The kernel upgrades a 301 or 302 to 303 only when it answers an Inertia
  (`X-Inertia`) `POST`, `PUT`, `PATCH` or `DELETE`. Any other response keeps
  its status: a write without `X-Inertia` that must be followed by a `GET`
  passes `Response::HTTP_SEE_OTHER` to `redirectToRoute()` or `redirect()`.
- `jsonResponse()`, `flash()` and `redirectBack()` keep their own names.
  `render()` is not part of the base: each host adapter renders its own way.
- `setContainer()` (`#[Required]`) only stores the container and returns the
  previous one, as Symfony's; `ContainerAwareInterface::setContainer()` has
  the same signature. `setRequest()` stores the
  request the kernel dispatches and runs the `initializeRequest()` hook, which
  fills `$params` and `$payload` from it; the controller never builds a
  request from the PHP globals.
- Host extension points: `preHandle()` (run by the kernel before every
  action), `handle()` (the adapter's page flow, never called by the kernel),
  and `initializeRequest()` (a subclass calls the parent).
- `isInertiaRequest()`, `inertiaLocation()` and `inertiaRedirect()` delegate
  to `InertiaAdapter`.
- `Http\Controller\ApiResponses` is the trait with the API helpers:
  `errorResponse()`, `created()`, `noContent()`, `notFound()`, `forbidden()`
  and `unauthorized()`. `AbstractApiController` uses it, and so can a host API
  base that extends the host page base instead. A class that uses it extends
  `AbstractController` and provides `jsonResponse()`.
- `errorResponse()` writes the error envelope of [Error responses](#error-responses).
  The `$debug` argument of `errorResponse()` reaches the body, as `debug`, only
  for a 5xx answered while the kernel runs with debug on (`debug: true` given
  to `HttpKernel` or `HttpKernelFactory::create()`), the rule the exception
  renderer follows. Otherwise it is dropped.

## Error responses

`HttpKernel` maps an exception to a status and a client-safe message, and
`DefaultExceptionRenderer` writes the body:

- A JSON error has one envelope, `{success: false, error, message}`, whoever
  writes it: `DefaultExceptionRenderer`, the 422 of a failed validation (which
  adds `errors`) and `ApiResponses::errorResponse()`. The envelope is the
  framework's own shape, not RFC 9457 problem details, and has no other code
  field. `error` is a machine code from one table, the same for a
  `MiddagException`, a Symfony HTTP exception, any other throwable and
  `errorResponse()`:

  | Status | `error` |
  |---|---|
  | any 5xx, a `MiddagException` and an untyped throwable included | `server_error` |
  | 401 | `unauthorized` |
  | 403 | `forbidden` |
  | 404 | `not_found` |
  | 405 | `method_not_allowed` |
  | 422 | `validation_failed` |
  | any other 4xx | `http_error` |
  | reserved for the CSRF check | `csrf_token_mismatch` |

  `csrf_token_mismatch` is reserved for the CSRF check; no status maps to it.
  `ApiErrorResponseKernelTest` tests each line of the table.
- Below 500, the response carries the exception's message: a
  `MiddagException`'s own message, or the message of a Symfony HTTP exception
  (its status text when that message is empty).
- A request exception from HttpFoundation (an untrusted or invalid `Host`,
  a malformed JSON body, an invalid method override: any
  `RequestExceptionInterface`) is a `400 Bad Request`, as in Symfony's
  `HttpKernel`. The renderer gets a `BadRequestHttpException` that wraps it,
  with the message `Bad Request`; the original message, which may echo client
  input, stays on the wrapped exception.
- A routing failure maps as in Symfony's `RouterListener`: no matching route
  is a `NotFoundHttpException` (404, message `Route not found`), a route that
  does not accept the method is a `MethodNotAllowedHttpException` (405,
  message `Method not allowed`) and the response carries the `Allow` header.
  The renderer gets the HTTP exception, with the routing exception as its
  previous exception.
- From 500, without debug, the response carries only a generic message:
  `Server Error` for a 500 and the status text for any other 5xx
  (`Service Unavailable` for a 503). This holds for a `MiddagException` too,
  even when its message was written for users. `HttpKernel` never passes an
  exception's own message for a 5xx to an `ExceptionRendererInterface` (the
  throwable itself still reaches it), and `DefaultExceptionRenderer`, without
  debug, replaces any message it is given for a 5xx.
- `DefaultExceptionRenderer` logs every 5xx at `error` level, with the
  exception message and `['exception' => $throwable, 'status' => $statusCode]`
  as context. It takes an optional PSR-3 logger as its second constructor
  argument (a `NullLogger` by default); the kernel's default renderer gets the
  container's `Psr\Log\LoggerInterface` when one is bound. A logger that
  throws does not change the response.
- `StandaloneKernel` maps a throwable that escapes its inner handler (one
  thrown by a PSR-15 middleware in front of the kernel, say) as `HttpKernel`
  does, through `DefaultExceptionRenderer` with its own debug flag, and logs a
  5xx to the PHP error log (`ErrorLogFallbackLogger`). `handle()` with
  `$catch` false catches nothing, as Symfony's `HttpKernel`: the throwable
  propagates, from an inner `HttpKernel` too (a request exception as a
  `BadRequestHttpException`, a routing failure as a `NotFoundHttpException`
  or `MethodNotAllowedHttpException`). Its `$type` argument has no effect: a
  sub-request runs as a main request.
- Debug is the host's decision. The `$debug` argument of `HttpKernel`,
  `HttpKernelFactory::create()` and `DefaultExceptionRenderer` is `?bool`,
  `null` by default: only `true` turns debug on; `null` means off, like
  `false`. The environment (`$_ENV['APP_DEBUG']`, the `MIDDAG_DEBUG`
  constant) is never read. With debug, a 5xx JSON body adds a `debug` object
  (message, class, file, trace) and a browser gets the developer page for a
  5xx. A 4xx response never carries a `debug` object.

## Response finalization

`HttpKernel` finalizes every response it returns, success or error alike (the
auth gate's refusals, a failed validation and a mapped exception included), as
Symfony's `kernel.response` listeners do:

1. `Vary: X-Inertia`;
2. the action's `#[Cors]`: `Access-Control-Allow-Origin`,
   `Access-Control-Allow-Credentials` and `Access-Control-Expose-Headers`;
3. the action's `#[Cache]` (Symfony's attribute), as Symfony's
   `CacheAttributeListener` applies it: only when the call reached the
   action (a refusal from `preHandle()`, argument resolution or a route
   middleware gets no cache header), only for a cacheable status, the
   directives and the `Expires` and `Vary` headers the controller set win,
   the class's and the method's attributes combine as in Symfony 8 (the
   method's wins for values and `public`/`private`, the class's for
   `noStore`), and
   `noStore`, `maxStale`, `staleWhileRevalidate` and `staleIfError` apply.
   `etag`, `lastModified` and a condition need Symfony's ExpressionLanguage:
   the kernel refuses them with a `LogicException` (a 500) before the action
   runs;
4. `Response::prepare()`, after a default `UTF-8` charset, just before the
   PSR-7 bridge: a HEAD request gets no body, a 204 or 304 has no body nor
   `Content-Type`, a `text/*` type carries its charset and cookies are
   `Secure` by default on HTTPS. `StandaloneKernel` prepares the responses it
   returns too, its own error responses included.

A CORS preflight (an `OPTIONS` request with `Origin` and
`Access-Control-Request-Method`) is answered only for a route whose action
carries `#[Cors]`: the route is matched by path with the requested method,
before authentication, and the answer is a 204 with the attribute's policy.
The route's host and scheme restrictions apply: a preflight over another
scheme, or on a path that differs from the route only by its trailing slash,
is not answered, because the actual request would get a 301 there.
Any other `OPTIONS` request is matched like any other method, so it usually
gets a 405 with `Allow`, or a 404. A policy with specific origins never
reflects another origin, and the wildcard origin cannot be combined with
credentials.

## Form conditions

`AbstractField::visibleWhen()`, `hiddenWhen()`, `requiredWhen()` and
`disabledWhen()` take a `ConditionOperator` and a value. Every kind reaches
the client as a `middag-io/ui` `FormCondition`; the server evaluates only
`requiredWhen()`, with these semantics:

- `matches`: the value is a regular expression pattern in the subset that
  ECMAScript without flags and PCRE share, without delimiters or flags
  (`'^[a-z]+$'`, not `'/^[a-z]+$/i'`). It reaches the wire unchanged. The
  server adds the delimiters itself and translates the pattern so it matches
  as the client's `new RegExp(pattern)` does: `\d`, `\w` and `\b` are
  ASCII-only, `\s` and `.` use the ECMAScript sets, `\uXXXX` is a code point,
  `[]` never matches and `[^]` matches any character. PCRE-only syntax
  (inline flags such as `(?i)`, `(*VERB)`, `\Q...\E`, `\A`, `\z`,
  `\p{..}`, `\x{..}`, possessive quantifiers, atomic groups) and `\S`
  inside a class are rejected. A rejected pattern, a pattern the server
  cannot compile, or a field value that is not a string evaluates to false
  without a warning; the reason goes to `Debug::trace()`. The server matches
  by code point, so a character outside the Basic Multilingual Plane counts
  as one character, where ECMAScript without the `u` flag sees two.
- `truthy` and `falsy`: falsy is null, false, 0, `'0'`, `''` and `[]`;
  everything else is truthy.
- `empty`: a missing field, null, `''` or `[]`. 0, `'0'` and false are not
  empty.

## Container

`Kernel\ContainerFactory::build()` and `getContainer()` are typed with
Symfony's `Symfony\Component\DependencyInjection\ContainerInterface`.

- The container is compiled on every boot and is not dumped to a cache file;
  services registered public stay public.
- The object returned today is a compiled `ContainerBuilder`, but that is not
  part of the promise: do not call builder-only methods (definitions, tags,
  compiler passes) on it. A later release may return a dumped container.
- The graph is configured in `BootstrapInterface::configure()`, which receives
  the `ContainerBuilder` before compilation.
- `build()` runs, in this order: the synthetic placeholders;
  `Kernel\ServiceDiscovery::register()` when a project root is given; the
  host's `configure()`; `Kernel\FrameworkDefaults::register()`; and
  `Kernel\Container\KernelPasses::register()`. A definition the host makes in
  `configure()` replaces a discovered one with the same id, as later
  definitions do in Symfony. The defaults are guarded, so a binding the host or
  the product already made wins.
- `build($bootstrap, $synthetics, $projectRoot, $namespace)`: the namespace is
  the PSR-4 prefix of `{$projectRoot}/src`. When it is null, `build()` reads it
  from the `autoload.psr-4` entry of `{$projectRoot}/composer.json` that maps
  `src/`, and fails with a `LogicException` that says how to pass it.

### Service discovery

`Kernel\ServiceDiscovery::register($builder, $projectRoot, $namespace, $exclude)`
registers every class under `{$projectRoot}/src` through Symfony's
`FileLoader::registerClasses()`, autowired and autoconfigured:

- The `exclude` globs are relative to `src/`. The default,
  `ServiceDiscovery::DEFAULT_EXCLUDE`, skips `Entity`, `Dto` and
  `Domain/Model` directories at any depth. Passing a list replaces it.
- Symfony's `#[Exclude]`, `#[When]` and `#[WhenNot]` decide per class, with
  the framework environment (`dev`, `test`, `prod`). `#[AsAlias]`, `#[Lazy]`,
  `#[Autowire]`, `#[Target]` and the other Symfony DI attributes work as in
  Symfony. A project interface with exactly one discovered implementation is
  aliased to it.
- There is no suffix rule. A class under `src/` that cannot be autowired (a
  scalar constructor argument without a default, a private constructor) fails
  the compile with Symfony's message. Exclude it with `#[Exclude]` or a glob.
- `config/services.php`, when present, is loaded after discovery, so its
  definitions win.
- Facade classes are never services: `register()` returns them, for
  `KernelPasses::register()`.
- Discovered services and the default bindings are public in this release.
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
event dispatcher contract. `Kernel\Contract\KernelInterface::dispatch(object
$event, ?string $eventName = null): object` has Symfony's signature; a host
implements it with `EventDispatcherRegistrar::resolve($container)`, which
fails loudly, naming the registrar, when the dispatcher is missing.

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
  `facadeSlot()`. The default slot is `AbstractFacade::class`. A product with
  its own kernel declares an abstract facade base whose `facadeSlot()` returns
  its own class, calls `ProductFacade::setFacadeContainer($container)` at
  boot, and moves `HookFacade` into its slot with
  `final class ProductHookFacade extends HookFacade { protected static function facadeSlot(): string { return ProductFacade::class; } }`.
  `clearResolvedInstances()` followed by `setFacadeContainer(null)` resets a
  slot.
- `setFacadeContainer()` on a slot that already holds another container
  replaces it and logs a warning through the new container's
  `Psr\Log\LoggerInterface`, or PHP's error log when it has none; the
  warning never throws, even when the logger fails. Before the
  new container is stored, the slot's cached and swapped instances are
  cleared, as by `clearResolvedInstances()`, so none of the previous container
  leaks. This differs from Laravel's `Facade::setFacadeApplication()`, which
  keeps them because a Laravel process has one application; here several
  kernels can share a process. Setting the same container again, or null,
  logs and clears nothing. Any facade accessor can be swapped: there is no
  list of protected services, as in Laravel.

## In-memory transport

`Bus\Transport\InMemoryTransport` extends Symfony Messenger's
`InMemoryTransport` and keeps its contract: `send()` adds a
`TransportMessageIdStamp`; a message sent with a `DelayStamp` is returned by
`get()` only once the delay has passed, on the optional PSR-20 clock of the
constructor (the system clock by default); `ack()` and `reject()` remove the
message by that id and throw Messenger's `LogicException` for an envelope
without it; `getSent()`, `getAcknowledged()`, `getRejected()` and `reset()`
expose and clear the history. A retry the worker sends back with a delay is
therefore drained only once it is due, as with any other transport.

## Password hashing

`Security\Contract\PasswordHasherInterface` has the method signatures of
Symfony's `PasswordHasherInterface`:

- `hash(string $plainPassword): string`,
  `verify(string $hashedPassword, string $plainPassword): bool` (the stored
  hash first) and `needsRehash(string $hashedPassword): bool`.
- `MAX_PASSWORD_LENGTH` is 4096 bytes. `NativePasswordHasher::hash()` refuses
  a longer plaintext with a `MiddagValidationException`, and `verify()`
  returns false for it without hashing.
- The plaintext parameters carry `#[\SensitiveParameter]`, so the password
  does not appear in stack traces.
- Unlike Symfony's `NativePasswordHasher`, a password is not pre-hashed before
  bcrypt, so hashes already stored stay verifiable; bcrypt reads only the
  first 72 bytes of a password.

Both `verify()` parameters are strings, so pass them by name to make the
order explicit:

```php
$hasher->verify(hashedPassword: $storedHash, plainPassword: $password);
```

## Depending on the framework safely

- Depend only on `@api` types.
- From `2.0.0`, require the framework with `^2.0`, or with the MINOR whose
  features you use. Only the MAJOR is shared across the libraries.
- The dependency direction only ever points downward: the framework never
  imports the proprietary layer, and OSS adapters never import the
  proprietary core namespace.
