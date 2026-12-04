# AGENTS.md — middag-io/framework

Claude Code and Codex read this file; there is no `CLAUDE.md` in this repository.

> A **durable** orientation guide for the agent: principles, boundaries, conventions, workflow.
> **Not a file index** (an index breaks on every move). To locate symbols, use Glob/Grep.
> **The codebase is the source of truth.** Live structure/counts come from `src/`, not from here.
> For the full technical architecture (pillars, bridge contracts, Eloquent parity, decisions) see
> the [Architecture](https://docs.middag.dev/framework/explanation/architecture) page on docs.middag.dev.

## Mental model in 30s

MIDDAG's **core** PHP framework: a **platform-agnostic** DDD base. You write your domain against
**contracts**, not against the host. The same code runs **standalone**, inside **Moodle**, or inside
**WordPress** — by swapping the adapter.

**Why it exists (the real value):** decoupling the domain from the host gives back **DX,
testability, portability and long-term maintenance** — business rules testable without booting a
whole host, reusable across platforms, surviving a platform swap/upgrade. It is not "leave the infra
to us": the win is your domain free of the host's prison.

**It does not reinvent the wheel:** it wraps **Symfony** (DI, http-kernel, routing, messenger,
validator), **PSR**, **Monolog** and **Inertia** under one coherent API. Less of our own code to
carry bugs.

It depends on **`middag-io/ui`** (contract builders) and has **zero** dependency on `middag-io/core`.

## Rule #1 — the OSS × proprietary boundary (the invariant everything respects)

| Layer                | Packages                                                 | What it is                                                                                                                                          |
|----------------------|----------------------------------------------------------|-----------------------------------------------------------------------------------------------------------------------------------------------------|
| **OSS** (Apache-2.0) | **this repo**, `middag-io/ui`, the Moodle/WordPress adapters | generic plumbing: DI, HTTP, query, forms, command bus, sync reaction, logging, Inertia                                                          |
| **Proprietary**      | separate, non-public packages | governed domain infrastructure built on top of the OSS (opt-in); the framework never imports it |

**INVARIANT (never violate):** the OSS framework **NEVER** imports proprietary code. The
dependency only points down (proprietary → OSS). If something here needs governed domain
infrastructure, **it is in the wrong place → it belongs to the proprietary layer**. The framework
exposes only the generic pipe (e.g. typed events go through Symfony's dispatcher, wired by
`Kernel\Container\EventDispatcherRegistrar`; a governed signal contract lives downstream).

**Adapters** implement the bridge contracts; an adapter **never** imports proprietary code;
governance runs first; the adapter delivers an opaque envelope.

## How the code is organised (the RULE, not the list)

**Concern-first** at the root of `src/`: each *concern* is a top-level directory (`Bus/ Database/
Persistence/ Form/ Http/ Kernel/ Logging/ Observability/ Shared/ Translation/ Exception/`, plus the
infra-port concerns `Mail/ Filesystem/ Security/`). **No** top-level `Infrastructure/`/`Service/`.

Inside each `src/<Concern>/`, **3 tiers** (a boundary-based rule, expected in every MIDDAG lib):

- **TIER-TYPE** (never empty when populated): `Contract/` (interfaces, `*Interface` suffix), `Enum/`,
  `Attribute/` — sub-namespaces *inside* the concern, they do not escape it.
- **TIER-SEAM** (boundary): a subfolder named by role/extension point, created **from the first
  file** (e.g. `Schema/`, `Resolver/`, `Mapper/`, `Handler/`). **Do not** promote later → PSR-4 ties
  namespace=path; promoting ripples the namespace across repos.
- **TIER-ROOT**: the concern's entry points + active-record bases (e.g. `Model`, `MessageBus`).

**Golden rule:** a subfolder marks *where you extend*, not "a place with ≥2 files". A one-file seam
is intentional. Each concern owns its own `Contract/` — there is **no** global `Contract/`.
(Full rule + examples: [Module layout convention](https://docs.middag.dev/framework/reference/module-layout-convention).)

### Concern purpose map (durable — no file names)

| Concern          | What it is for                                                                                                                                            |
|------------------|-----------------------------------------------------------------------------------------------------------------------------------------------------------|
| `Bus/`           | CQRS: `CommandBus` sync + async via `MessageBus` + transport routing (`InMemoryTransport`, the OSS default). |
| `Database/`      | connection abstraction (`ConnectionAdapterInterface`) + SQL dialect + schema builder/migrations; OSS default `PdoConnectionAdapter`                               |
| `Persistence/`   | `AbstractRepository`/`AbstractMapper` + the **immutable** QueryBuilder + the `Model` active record + `Page` (pagination). |
| `Form/`          | `AbstractForm` + `FormValidator` + field types + the Inertia renderer (an impl of `Middag\Ui\Form\FormRendererInterface`)                                  |
| `Http/`          | Symfony `HttpKernel` registered by `HttpKernelFactory` + the framework's `kernel.*` listeners + optional PSR-15 edge (`Psr15RequestHandler`) + Inertia (v3 protocol) + FormRequest + two-phase route middleware (`#[Middleware]`) + the auth gate (`#[Auth]` with rich `CapabilityRequirement`) |
| `Kernel/`        | `ContainerFactory` (boot/DI) + `ServiceDiscovery` (Symfony `registerClasses()`) + `FrameworkDefaults` + `KernelPasses` (swap, visibility, `EventDispatcherRegistrar`) + `AbstractModule` + `AbstractFacade` + `HookManager` (per-instance) |
| `Logging/`       | `LoggerFactory` (Monolog) per module/channel + `RotatingStreamHandler`                                                                                     |
| `Observability/` | `ErrorReporterInterface` port (`NullErrorReporter`/`SentryErrorReporter`) + `ProfileCollectorInterface` profiling sink (single `bus`/`hook`/`query` timeline) |
| `Mail/`          | `MailerInterface` port + `Mail`/`Address`/`Attachment` value objects (`cid:` embeds); OSS default `NullMailer`; adapters map onto the host sender          |
| `Shared/`        | cross-cutting: DTOs, enums (`Operator`/`DebugMode`), utils, `Attribute/TrustedOutput` (an output-trust marker; behaviour in the host adapter) |
| `Translation/`   | the i18n contract (`TranslatorInterface`) + OSS default `FallbackTranslator` (standalone); adapters wrap `get_string`/`__`                                 |
| `Exception/`     | a typed, status-mapped hierarchy read by Symfony's `ErrorListener` and rendered by `DefaultExceptionRenderer`                                                                                    |

### Domain-model libs (DDD)

The 3-tier rule holds for the other libs, but libs that model a domain (bounded contexts in
the proprietary core) accommodate tactical building blocks: ports → `Contract/` (TIER-TYPE);
`Aggregate/`/`ValueObject/`/`Event/`/`Policy/`/`Service/` as seams (TIER-SEAM); the aggregate root +
entities → the context root (TIER-ROOT). **Open decision:** whether domain libs layer
`Domain/Application/Infrastructure` (hexagonal) on top of concern-first or stay flat-concern — layers
are orthogonal to the 3-tier and compose with it. Decide per-lib when the first domain lib is structured.

## Bridge contracts and locked decisions

The bridge contracts adapters implement (with their OSS defaults) live in
[Bridge contracts](https://docs.middag.dev/framework/reference/bridge-contracts); the locked decisions are indexed on the
[Architecture](https://docs.middag.dev/framework/explanation/architecture) page. In short: the framework defines interfaces and adapters implement them; the
QueryBuilder is immutable (execution is the adapter's, via `ConnectionAdapterInterface`); there is one
sync bus + async via Messenger.

## Decision records

Architecture decisions live in [`docs/decisions/`](docs/decisions/) as `FW-NNN` records in the
MIDDAG-MADR compact format: frontmatter, then Context → Considered Options
→ Decision → Consequences → Enforcement. A record states **why** (the choice, the alternatives, the
consequences); specification (class lists, catalogs, pipelines, naming tables) lives in the reference
docs its Enforcement table points to, mostly at docs.middag.dev (`docs-middag-dev`,
`docs/framework/`). Ids are never reused. OSS records never cite proprietary record ids. `deciders`
is a role id (`leadership`), never a person.

**`domains` vocabulary** (a record uses only these): `framework`, `http`, `forms`, `rendering`,
`events`, `bus`, `content`, `exceptions`, `portability`, `kernel`, `persistence`, `database`,
`adapters`.

## DDD/util ownership split

The framework keeps only generic contracts and plumbing. Domain base implementations and MIDDAG
vocabulary live downstream:

- `Persistence\Contract\EntityInterface` stays here as the generic persistence contract.
- `AbstractEntity`, `AbstractValueObject`, `Shared\Util\Format` and `Shared\Util\Validator` live in
  `middag-io/core`.
- Legacy/speculative `abstract_service`, faker helpers and generic validator packages are not part of
  the framework surface.

## How to work here

- **Gates (everything green before any delivery):** `composer check` (PHPStan L6 + PHP-CS-Fixer +
  Rector, dry-run) **&&** `composer test` (PHPUnit). Auto-fix: `composer fix` (style+rector) or
  `composer fix:all` (style→rector→style; settles formatting after Rector).
- **Style:** `declare(strict_types=1)` in every file; PSR-12 + camelCase; cover new behaviour with a
  test. `@api` = public surface (enters the generated xRef/docs); `@internal` = internal. Full guide:
  [`CONTRIBUTING.md`](CONTRIBUTING.md).
- **Commits:** Conventional Commits; **NEVER** `Co-Authored-By`. One scope per commit (the commit-msg
  hook rejects comma multi-scope). The `middag-php-*` libraries share only the MAJOR version; the MINOR is per
  library. The maintainers open and close each repository's `2.N` window, and a `feat:` needs it open
  (or a MAJOR window). Until `2.0.0` a break ships as `feat:`, never with `!` or a `BREAKING CHANGE:` footer. The PR check
  `php-version-family-check / check` reads the repository variable `PHP_LIBS_OPEN_RELEASE`, set per repository; keep a waiting PR current by merging `main` (never rebase/force-push).
  Policy: [Versioning and compatibility](https://docs.middag.dev/libraries/reference/versioning-and-compatibility).
  Branch base: `main`.
- **Repo boundary:** this repo is OSS (Apache-2.0). It depends only on `middag-io/ui` and never on
  the proprietary layer; the framework defines contracts that downstream packages implement.

## State

The framework is **public on the `1.x` line** (Apache-2.0).
The 1.x line is pre-stable and unsupported: it gets no backports or security fixes, and the move to 2.0.0 is a clean cut. It crosses
`2.0.0` with the whole `middag-php-*` version family (shared MAJOR only), on a cut
the product owner decides — the public surface is in [`API-STABILITY.md`](API-STABILITY.md), the support rules on
[Versioning and compatibility](https://docs.middag.dev/libraries/reference/versioning-and-compatibility). Technical documentation lives on
**docs.middag.dev** (`docs-middag-dev`, `docs/framework/`); this repository keeps only the README,
`API-STABILITY.md` and `docs/decisions/`, and every other file under `docs/` is a one-line pointer.
