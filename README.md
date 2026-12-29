<div align="center">

# middag-io/framework

**Symfony-grade DDD architecture that runs inside a Moodle or WordPress plugin, or standalone.**

[Documentation](https://docs.middag.dev) · [Where it runs](#where-it-runs) · [Professional services](#professional-services) · [GitHub](https://github.com/middag-io/middag-php-framework)

[![CI](https://github.com/middag-io/middag-php-framework/actions/workflows/ci.yml/badge.svg)](https://github.com/middag-io/middag-php-framework/actions/workflows/ci.yml) [![License: Apache 2.0](https://img.shields.io/badge/License-Apache_2.0-blue.svg)](https://opensource.org/licenses/Apache-2.0) [![PHP](https://img.shields.io/badge/php-%5E8.3-777BB4.svg)](https://www.php.net/) [![PHPStan](https://img.shields.io/badge/PHPStan-level%206-brightgreen.svg)](https://phpstan.org/)

[![Packagist Version](https://img.shields.io/packagist/v/middag-io/framework.svg)](https://packagist.org/packages/middag-io/framework) [![Packagist Downloads](https://img.shields.io/packagist/dt/middag-io/framework.svg)](https://packagist.org/packages/middag-io/framework)

</div>

## About

`middag-io/framework` is a platform-agnostic PHP framework for building business domains that do not depend on their host. You write your domain, services, forms and queries against contracts, then run the same code inside a Moodle plugin, a WordPress plugin, or as a standalone app by swapping a thin adapter. Controllers are the thin edge: on a host, a controller extends that adapter's base controller (see [Where `#[Auth]` is enforced](#where-auth-is-enforced)).

> Your domain should not know, or care, where it runs.

Status: `2.0` release candidate. From `2.0.0` the framework is part of the open-source `middag-php-*` version family, which shares only the MAJOR: a minor never breaks, and each package is required with `^2.0`, or with the MINOR whose features you use (see [`API-STABILITY.md`](API-STABILITY.md)). License: Apache-2.0.

## Why middag-io/framework?

Plugin code couples business logic straight to the host: `$DB`, `$CFG` and `mform` on Moodle, `$wpdb` on WordPress. That coupling is exactly what makes a plugin impossible to test without booting a full host, impossible to reuse on another platform, and fragile on every upgrade. This framework breaks the coupling, and gives you back four things:

- **Testable** — exercise your domain against an in-memory database, with no host running. The suite proves it.
- **Portable** — write the domain once; host it on Moodle, WordPress, or nothing at all, by changing one adapter.
- **Maintainable** — the domain outlives platform upgrades and migrations, because it never depended on the platform.
- **Familiar** — one coherent API over Symfony, PSR, Monolog and Inertia, not a new dialect to learn.

## Built on giants

We did not reinvent the wheel. Under the hood it is Symfony (dependency injection, HttpFoundation, routing, Messenger, Validator), plain PSR contracts (the HTTP kernel is Symfony's own `HttpKernel`, with PSR-15 as an optional edge), Monolog and Inertia, wrapped in a single host-agnostic API. Less of our code to carry bugs, battle-tested foundations underneath.

## Works like Symfony

A Symfony name means Symfony behaviour. Where the framework exposes a Symfony component, attribute, service id or event, it behaves as Symfony does, call by call: `#[Route]` and its every argument, the `kernel.*` events and their order, `#[AsEventListener]` and the event aliases, `#[MapRequestPayload]` and the other value resolvers, the Validator and its constraints, `#[AsMessageHandler]` and Messenger's own console commands, Symfony's session and flash bag.

It is not `FrameworkBundle`, so some things are deliberately different or deliberately absent: there are no bundles, no SecurityBundle, no Symfony Form and no Twig; services stay private; a routed controller must already be a service; three Symfony route attributes are refused at load time because this kernel has no listener for them; and a failed validation answers a browser with a 303 back, a JSON client with an envelope and a problem-details client with RFC 9457.

**Every difference is written down, each with its reason:** [Works like Symfony](docs/works-like-symfony.md). A difference that is not on that page is a bug. The normative text is [`API-STABILITY.md`](API-STABILITY.md).

## Installation

Requires PHP `^8.3` (8.3, 8.4, 8.5 and 8.6) and the `intl`, `json`, `mbstring` and `pdo` extensions; `curl` is recommended for the HTTP client. Every Symfony component it depends on is required as `^7.4 || ^8.1`: PHP 8.3 resolves Symfony 7.4, PHP 8.4, 8.5 and 8.6 can resolve 8.x. Runs standalone or behind a host adapter.

```bash
composer require "middag-io/framework:^2.0@RC"
```

While `2.0` is a release candidate, the `@RC` flag (or `"minimum-stability": "rc"` in your `composer.json`) is needed, because the framework and `middag-io/ui` are published as release candidates.

## Quick start

A runnable hello world: three files, one command. CI runs exactly these blocks (the `readme-hello-world` job), so they stay correct.

<!-- readme-hello-world: composer.json -->
```json
{
    "name": "acme/hello",
    "require": {
        "middag-io/framework": "^2.0@RC"
    },
    "minimum-stability": "rc",
    "prefer-stable": true,
    "autoload": {
        "psr-4": {
            "App\\": "src/"
        }
    }
}
```

<!-- readme-hello-world: src/HelloController.php -->
```php
<?php

declare(strict_types=1);

namespace App;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HelloController
{
    #[Route('/', name: 'hello', methods: ['GET'])]
    public function __invoke(): Response
    {
        return new Response('Hello, world!');
    }
}
```

<!-- readme-hello-world: public/index.php -->
```php
<?php

declare(strict_types=1);

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__) . '/vendor/autoload.php';

StandaloneApp::create(
    projectDir: dirname(__DIR__),
    environment: 'dev',
    debug: true,
    authenticator: NoAuthenticator::None,
    accessDefault: AccessDefault::Public,
)->run(Request::createFromGlobals());
```

```bash
composer install
php -S 127.0.0.1:8000 public/index.php
curl http://127.0.0.1:8000/   # Hello, world!
```

`StandaloneApp::create()` takes typed named options and nothing else: `authenticator` has no default, an error hides its details unless `debug` is true, a route with no mark is closed unless `accessDefault` is `Public`, and `NoAuthenticator::None` is the only way to run without login. Discovery registers every class under `src/`, the routes come from `#[Route]`, and the composition adds the session, CSRF on every unsafe request, security headers, a rate limit of 120 requests per minute per client, and an error page with no detail outside debug. Somebody has to say the environment, with the option or with `APP_ENV`. In production, pass `debug: false` (`true` is refused there) and `trustedHosts` (required then), and `trustedProxies` when a proxy sits in front. The whole path, with an authenticator, modules, the console and a queue, is in [the standalone tutorial](docs/standalone.md); `tests/Fixtures/App` is a complete example application.

### A controller with your domain

A controller that loads your domain and renders an Inertia page: a route declared with Symfony's `#[Route]` attribute, a domain service injected by the container, and not a single host API in sight.

```php
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\Inertia\InertiaAdapter;
use Middag\Framework\Http\Inertia\InertiaResponse;
use Symfony\Component\Routing\Attribute\Route;

final class CourseController extends AbstractController
{
    #[Route('/courses', name: 'courses')]
    public function index(CourseCatalog $catalog): InertiaResponse
    {
        // CourseCatalog is your own domain service, injected by the container.
        // No $DB, no $CFG, no host — just your code, described in PHP.
        return InertiaAdapter::render('Courses/Index', [
            'courses' => $catalog->published(),
        ]);
    }
}
```

`InertiaAdapter::render()` returns the `InertiaResponse` unconverted: the controller returns it, and the kernel's `InertiaRequestListener` turns it into the HTTP response on `kernel.view`, only for the main request it serves. A sub-request, or a guest plugin inside another plugin's request, gets a `LogicException` instead of a page built with the serving plugin's props.

Props every page needs (the signed-in user, the locale) come from a shared props provider: a service that implements `SharedPropsProviderInterface`. It is autoconfigured with the tag `middag.inertia.shared_props`, stays private, and the listener calls it once on the main request; the tag's `priority` attribute orders providers, and two providers of the same key fail with a `LogicException`.

```php
use Middag\Framework\Http\Inertia\SharedPropsProviderInterface;
use Symfony\Component\HttpFoundation\Request;

final readonly class AccountProps implements SharedPropsProviderInterface
{
    public function __construct(private AccountDirectory $accounts) {}

    public function provide(Request $request): array
    {
        return [
            'locale' => $request->getLocale(),
            // A closure is resolved only when the page is built, and skipped by a partial reload.
            'account' => fn (): ?array => $this->accounts->current($request),
        ];
    }
}
```

`CourseCatalog` is your service and `index()` stays plain PHP, so the domain it calls runs unchanged standalone, inside Moodle, or inside WordPress. On a host, the controller itself extends the adapter's base controller instead of `AbstractController`; the method body does not change.

The `#[Route]` attribute is read by `RouteLoader`, which fills the `RouteCollection` the HTTP kernel matches. It delegates to Symfony's own attribute loader, so every `#[Route]` argument (methods, requirements, host, schemes, priority, localized paths, a class-level `#[Route]` and so on) works as in Symfony, and `_controller` is the array `[class, method]`. The rules are in [`API-STABILITY.md`](API-STABILITY.md#route-attributes).  A route with `env` (`#[Route('/debug', env: 'dev')]`) is loaded only when `RouteLoader` gets that environment (`new RouteLoader(env: 'dev')`, Symfony's `dev`/`test`/`prod`); without one, such a route does not exist and answers 404, see [Route env](API-STABILITY.md#route-env). A `condition` sees `request`, `context` and `params` as in Symfony and needs `symfony/expression-language` (`composer require symfony/expression-language`); without it the route fails when it loads. A host adapter builds the loader for you and decides which environment it passes. The standalone composition loads the routes of every controller its discovery registered.

The kernel is Symfony's `HttpKernel`, and the framework's own pieces are listeners on its events: the access gate, route middleware, CORS, Inertia, the error renderer. [`docs/request-lifecycle.md`](docs/request-lifecycle.md) lists the events in order and where each piece runs. A PSR-15 pipeline can sit in front of it through `Http\Psr15\Psr15RequestHandler`.

`ContainerFactory::build()` and `getContainer()` return Symfony's `ContainerInterface`: the container is compiled on every boot and its services stay public, but configure it only through `BootstrapInterface::configure()`, which receives the `ContainerBuilder`; do not call builder methods on the built container.

Action arguments resolve by name through Symfony's `ArgumentResolver`: the `Request`, services (a controller is a service tagged `controller.service_arguments`), route values coerced to scalars, backed enums, dates and Symfony uids (an invalid route value is a 404), variadics, defaults, and `null` for an absent nullable argument. A DTO comes from Symfony's `#[MapRequestPayload]`, `#[MapQueryString]` and `#[MapUploadedFile]`; a failed validation is the framework's 422. Route middleware has two phases, `before()` and `after()`. See *Route arguments* in [`API-STABILITY.md`](API-STABILITY.md).

An action may also return an array, a `JsonSerializable` or another object, and the kernel answers it as JSON; `null` or a scalar is a `LogicException`, so a forgotten `return` is an error rather than a 200 with `{}`. See *Controller return values* in [`API-STABILITY.md`](API-STABILITY.md).

Error detail stays off unless the container's `kernel.debug` parameter is `true`, set before `KernelPasses::register()`; the kernel does not read `APP_DEBUG` or `MIDDAG_DEBUG`. With it on, only a 5xx response shows the exception (the JSON `debug` object or the developer page); a 4xx response never does. The rules are in [`API-STABILITY.md`](API-STABILITY.md).

### Controller helpers

`AbstractController` keeps the names and signatures of Symfony's `AbstractController` where it has the same helper: `redirect()`, `redirectToRoute(string $route, array $parameters = [], int $status = 302)`, `generateUrl()` and `createNotFoundException()`. A route name with no route throws Symfony's `RouteNotFoundException`. The kernel upgrades a 301 or 302 that answers an Inertia `PUT`, `PATCH` or `DELETE` to 303, so an Inertia form needs no explicit status; a redirect after `POST` keeps its status. Any other write keeps the status it gets: a `PUT`, `PATCH` or `DELETE` sent by `fetch()` follows a 302 with the same method, so pass `Response::HTTP_SEE_OTHER` when the client must re-`GET` the target.

```php
use Middag\Framework\Http\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;

final class TaskController extends AbstractController
{
    public function complete(int $id, TaskList $tasks): RedirectResponse
    {
        $task = $tasks->find($id) ?? throw $this->createNotFoundException('Task not found');
        $tasks->complete($task);

        return $this->redirectToRoute('tasks.show', ['id' => $id]);
    }
}
```

The controller reads the request the kernel dispatches (`setRequest()`), never the PHP globals. A host adapter extends the base through `handle()` and the `initializeRequest()` hook, which runs each time a request is bound. `isInertiaRequest()`, `inertiaLocation()` and `inertiaRedirect()` delegate to `InertiaAdapter`. `jsonResponse()` and `flash()` keep their own names; `render()` belongs to each host adapter.

`AbstractApiController` answers JSON only and takes its error helpers (`errorResponse()`, `created()`, `noContent()`, `notFound()`, `forbidden()`, `unauthorized()`) from the `ApiResponses` trait, which a host API base can use on its own. `errorResponse()` writes the same envelope as the kernel's exception renderer, `{success: false, error, message}`, with `error` taken from the status by the table in [Error responses](API-STABILITY.md#error-responses). The `$debug` argument of `errorResponse()` reaches the body only for a 5xx while the kernel runs with `debug: true`.

### Cross-origin calls

There is no global CORS preflight. A route called from another origin declares `#[Cors]`, and its `headers` must list every non-simple request header the client sends; without `headers`, a browser refuses a `Content-Type: application/json` request:

```php
use Middag\Framework\Http\Attribute\Cors;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/tickets', methods: ['POST'])]
#[Cors(origins: ['https://app.example.test'], methods: ['POST'], headers: ['Content-Type'])]
public function create(): Response { /* ... */ }
```

A preflight from an origin or for a method the policy does not allow gets a 204 without CORS headers, as NelmioCorsBundle answers it. A preflight is answered only where the actual request would reach the route: over another scheme than the route requires, or on a path that differs from it only by its trailing slash, it goes through normal matching.

### Sessions

The session is Symfony's `Session` over a storage chosen per target. On the standalone target it starts with strict mode, cookies only, `HttpOnly`, `SameSite=Lax` (a stricter php.ini value is kept) and `Secure` when the request is secure, which honours a trusted proxy. A response that used the session is `private`. Login rotates the session id and the CSRF token, and logout invalidates the session. A host supplies its own session storage. See [Session](API-STABILITY.md#session) and [CSRF](API-STABILITY.md#csrf).

### Where `#[Auth]` is enforced

`#[Auth]` is a declaration; the kernel that dispatches the controller enforces it.

- **Standalone:** the framework's HTTP kernel decides access in one place, `AccessGate`, before the controller runs: with an `AuthenticatorInterface` registered in the container a route requires login unless it declares `#[Auth(login: false)]`, and the capabilities of `#[Auth]` are checked through a `CapabilityCheckerInterface`. A declaration whose port is missing fails the boot, and a request that changes state needs a valid CSRF token (a 403 with the code `csrf_token_mismatch` otherwise). The controller carries no access code. See [Security defaults](API-STABILITY.md#security-defaults) and `middag:routes:access`.
- **On a host:** login and capabilities are checked by the adapter, and only on controllers that extend the adapter's base controller. The adapters fail closed: they refuse a controller that declares `#[Auth]` outside their base, and the WordPress adapter refuses `#[Auth]` on a REST controller registered imperatively, instead of running it without the check.
- **Platform attributes:** the adapter registers a `kernel.controller` listener below priority 64, which runs after the framework's gate for every dispatched route, a public route (`#[Auth(login: false)]`) included, so a platform attribute on a public action (a CSRF opt-out, say) still reaches the controller.

And the proof of decoupling: the query layer runs with no host at all, over a plain PDO connection.

```php
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Query\QueryBuilder;

$conn = new PdoConnectionAdapter(new PDO('sqlite::memory:')); // CI tests SQLite; a MySQL dialect also ships, a PostgreSQL one does not

// The QueryBuilder is mutable: each call changes it, so branch with clone(). ::on() binds a connection, so the terminals execute.
$courses = QueryBuilder::on($conn, 'courses')
    ->where('published', true)   // equality shortcut
    ->orderBy('title')
    ->get();                     // array<int, array<string, mixed>>
```

Values are always bound as parameters. Table names, columns (including the record keys `insert()`, `Model::save()` and `AbstractRepository::save()` write), aliases, the select list and the order direction are checked against an allowlist (`[A-Za-z_][A-Za-z0-9_]*` per dotted segment, `[AS] alias`, `*`, `asc`/`desc`) and anything else throws an `InvalidArgumentException` before SQL is built. A plain string is always checked, so an aggregate or a function (`COUNT(*)`, `SUM(amount)`) goes through an `Expression`, which the builder writes verbatim:

```php
use Middag\Framework\Persistence\Query\Expression;

$totals = QueryBuilder::on($conn, 'orders')
    ->select('customer_id', new Expression('SUM(amount) AS spent'))
    ->groupBy('customer_id')
    ->having(new Expression('SUM(amount)'), '>', 100) // the value is still bound
    ->get();
```

`select()`, `addSelect()`, `orderBy()`, `groupBy()` and the left side of `having()` and `where()` take an `Expression`; `count()`, `sum()`, `avg()`, `min()` and `max()` build their own aggregate. An `Expression` is not checked or quoted: never build one, or an identifier, from user input; map a user's choice onto a fixed list. The rules are in [`API-STABILITY.md`](API-STABILITY.md#sql-identifiers).

A `Model` is closed to mass assignment by default (`$guarded = ['*']`, as in Eloquent): declare `$fillable` for the keys `create()` and `fill()` may set, and `$hidden` for the attributes `toArray()`, `jsonSerialize()` and Inertia props leave out (also when the model sits in a `paginate()` page or inside a DTO prop):

```php
use Middag\Framework\Persistence\Model;

final class Account extends Model
{
    protected string $table = 'accounts';

    protected array $fillable = ['name', 'email', 'password'];

    protected array $hidden = ['password'];
}
```

The rules are in [`API-STABILITY.md`](API-STABILITY.md#model-mass-assignment).

## What's inside

Generic plumbing, organised by concern (each concern owns its own `Contract/`):

| Concern | What it does |
|---|---|
| **Kernel** | Symfony DI container booted from a `BootstrapInterface`, service discovery of the whole `src/` tree by Symfony's `registerClasses()` (`ServiceDiscovery`: an `exclude` glob, `Entity`, `Dto` and `Domain/Model` by default, plus `#[Exclude]`, `#[When]`, `#[WhenNot]`, `#[AsAlias]` and `#[Lazy]`; an interface with one implementation is aliased; `config/services.php` and the host's definitions win over discovered ones), the framework's guarded default bindings (`FrameworkDefaults`), `AbstractModule`, `AbstractFacade` (static proxies to container services, as Laravel's facades: `swap()` rebinds the accessor for every later resolution, one slot per facade base, and a method the service does not declare as public reaches its `__call()`), and a per-instance WordPress-style `HookManager`. |
| **Http** | Symfony's `HttpKernel` registered by `HttpKernelFactory`, with the framework's listeners (access gate, two-phase route middleware, CORS, Inertia, error rendering), an optional PSR-15 edge (`Psr15RequestHandler`), the `ResponseEmitterInterface`, attribute routing (Symfony's `#[Route]`, read into a `RouteCollection` by `RouteLoader`), declarative auth (`#[Auth]` with rich `CapabilityRequirement` support), per-route middleware (`#[Middleware]`, `before()` and `after()`), `AbstractController` / `AbstractApiController`, and `AbstractFormRequest`. |
| **Inertia** | The Inertia v3 page object with `component`, `props`, `url` and `version`, plus lazy (`optional`), deferred (`defer`, `deferredProps`), rescued (`rescuedProps`) and merge props (`merge` / `deepMerge`, `matchPropsOn`), partial reloads and asset versioning (the version is `{contract}.{build}`, the page contract version of middag-io/ui and the build, so a client holding a page from before a contract or build change gets the 409 and reloads). Not emitted yet: the page-level `flash` (flash messages travel as a shared prop), `encryptHistory`, `clearHistory`, `prependProps`, `scrollProps`, `onceProps` and `sharedProps`, and there is no server-side rendering. |
| **Form** | `AbstractForm` over the `FormValidatorInterface` contract, a set of field types (text, select, date, file, and more), and an Inertia renderer. |
| **Runtime** | `Runtime\StandaloneApp`: the standalone composition. One `create()` call with closed, typed options builds the container, the HTTP kernel, the console (Messenger and Scheduler commands) and the listeners in a fixed order: trusted hosts and proxies, rate limit, CORS, session, flash, access gate with CSRF, security headers. Modules come from a closed list (`ModuleLoader`). |
| **Persistence** | A mutable `QueryBuilder` (branch with `clone()`), an active-record `Model`, `AbstractRepository` / `AbstractMapper`, and `Page` pagination. |
| **Database** | `ConnectionAdapterInterface` with a default `PdoConnectionAdapter`, a SQL dialect layer, and a schema builder with migrations. |
| **Bus** | One Symfony Messenger bus assembled by definitions that mirror FrameworkBundle (`MessengerDefinitions`, `MessengerConfigurator`, `MessengerOptions`): handlers by `#[AsMessageHandler]`, routing by `#[AsMessage(transport:)]`, Symfony's retry and failure-transport listeners, a `doctrine://` transport factory over the container's DBAL connection, and a `CommandSerializer` that keeps the queue-row payload contract. A message with no route is handled inline. The framework has no shadow bus, worker or retry types of its own. |
| **Infrastructure** | Symfony contracts for the rest: an HTTP client (`GuardedHttpClient` pins the address it checked on every hop and refuses private networks by default; retries run through it), PSR-16 and Contracts cache over a filesystem pool, and Symfony's translator with a `TranslationProbeInterface` for `has()`. Each port has a conformance kit for host adapters. |
| **Logging** | A Monolog-backed `LoggerFactory` per channel, with a `RotatingStreamHandler`. |
| **Mail** | Symfony Mailer is the port (`MailerInterface`, `Email` from `symfony/mime`), built by `MailerFactory` over `null://null` by default. A host adapter extends `AbstractHostTransport`, which refuses anything but an `Email`, unsupported envelope recipients and CR/LF in headers before `deliver()`, and runs the `MailTransportConformanceTestCase` kit. |
| **Observability** | An `ErrorReporterInterface` port (`NullErrorReporter` default, `SentryErrorReporter` behind a composer `suggest`) plus a `ProfileCollectorInterface` sink that gives bus, hook and query events a single profiling timeline. |
| **Security** | Symfony's `PasswordHasherInterface` with its `NativePasswordHasher` as the default (bcrypt pre-hash above 72 bytes, a 4096-byte limit), plus an HMAC `SignatureVerifierInterface` for webhooks whose `verifyFresh()` checks a timestamp that is part of the signed payload. |
| **Shared / Exception** | DTOs, enums and utilities, plus a typed exception hierarchy mapped to HTTP status codes. |

Full API reference, guides and examples live in the hub: **https://docs.middag.dev/framework/explanation/overview**.

Typed events, hooks and the host event bridge are three different tools: [Events × hooks × host bridge](docs/events-hooks-host-bridge.md) says which one to use.

## Where it runs

| Target | How |
|---|---|
| **Standalone** | `Runtime\StandaloneApp::create()` (see the quickstart and [the standalone tutorial](docs/standalone.md)); its console runs the worker as `messenger:consume`. |
| **Moodle** | The OSS [`middag-io/moodle`](https://github.com/middag-io/middag-php-moodle) adapter (`MoodleBootstrap` plus the bridge contracts). |
| **WordPress** | The OSS [`middag-io/wordpress`](https://github.com/middag-io/middag-php-wordpress) adapter (`WpBootstrap` plus the bridge contracts). |

An adapter is a thin layer that implements the bridge contracts (`BootstrapInterface`, `ConfigResolverInterface`, `ConnectionAdapterInterface`, `HostEventBridgeInterface`, `UserContextResolverInterface`, Symfony's `TranslatorInterface`). Every port has an open-source default or is optional: `EnvConfigResolver`, `PdoConnectionAdapter`, `SessionUserContextResolver` (or `NullUserContextResolver`) and `StandaloneTranslator` ship in this package, so the framework runs standalone with no adapter at all. `BootstrapInterface` is written by the app or the adapter, and the ports with no default here are listed, with who fulfils each, in [Ports without an open-source implementation](API-STABILITY.md#ports-without-an-open-source-implementation). Form rendering goes through `FormRendererInterface`, which lives in `middag-io/ui`.

## Open source and MIDDAG

The framework, the Moodle and WordPress adapters, and `middag-io/ui` are open source under Apache-2.0. Questions about the open-source projects go to [opensource@middag.io](mailto:opensource@middag.io).

Async work with retries is open source: this package wires Symfony Messenger and Scheduler with a durable Doctrine transport (it needs `doctrine/dbal` and `symfony/doctrine-messenger`), Symfony's retry strategy per transport, a failure transport and recurring commands. MIDDAG's proprietary packages are built on top of it and add governed infrastructure, for example governed jobs: a persisted job record with attempt history, correlation, deduplication and audit. They are opt-in, for when a domain outgrows the basics. The framework never imports a proprietary package; the dependency only ever points downward.

## Professional services

Adopting the framework, building a custom adapter, or migrating a legacy plugin to a testable domain? MIDDAG offers consulting and custom development. Reach us at [services@middag.io](mailto:services@middag.io) or visit [middag.io](https://middag.io) for more.

## Development

```bash
composer test    # PHPUnit
composer test:cases   # the cases of middag-io/test-cases, see tests/Cases/README.md
composer check   # PHPStan (level 8) + PHP-CS-Fixer + Rector, all dry-run
composer check:stan:ceiling   # PHPStan against PHP 8.6, the newest supported version
composer fix     # auto-fix style and Rector (composer fix:all re-settles formatting afterwards)
composer lint         # parse every file on the local PHP (php -l), no Docker
composer lint:php83   # the same lint on a real PHP 8.3 (Docker); fails without Docker
```

CI runs the static checks, `composer lint` among them, on PHP 8.3, the floor, and the tests on 8.3, 8.4, 8.5 and 8.6 with the platform pinned to 8.3.0. On 8.6, the ceiling, PHPStan runs again with `.phpstan-ceiling.neon` (`composer check:stan:ceiling`, `phpVersion` 80600). A `highest` job removes the pin, resolves the highest versions on 8.4, 8.5 and 8.6 and fails unless Symfony resolved to 8.x.

Git hooks are wired automatically on install; the `commit-msg` hook enforces [Conventional Commits](https://www.conventionalcommits.org/), and releases are cut by [release-please](https://github.com/googleapis/release-please).

## Help and status

- **Status:** support starts at 2.0.0. See https://docs.middag.dev/libraries/reference/versioning-and-compatibility
- **Questions and bugs:** https://github.com/middag-io/middag-php-framework/issues
- **Security reports:** see [`SECURITY.md`](SECURITY.md) (do not open a public issue).
- **Changes:** every release is listed in [`CHANGELOG.md`](CHANGELOG.md).

## Contributing

See [`CONTRIBUTING.md`](CONTRIBUTING.md) for the workflow, coding standards and quality pipeline. Please also read the [`CODE_OF_CONDUCT.md`](CODE_OF_CONDUCT.md). Found a security issue? Follow [`SECURITY.md`](SECURITY.md).

Building on the framework? [`API-STABILITY.md`](API-STABILITY.md) defines the `@api` public surface (what is covered and what is not), the version family from `2.0.0` (shared MAJOR, per-library MINOR and PATCH, siblings required with `^2.N`), the deprecation and support rules, and links to [Versioning and compatibility](https://docs.middag.dev/libraries/reference/versioning-and-compatibility).

## License

Licensed under the Apache License, Version 2.0. See [`LICENSE`](LICENSE). Copyright 2026 MIDDAG.
