# Writing a host adapter

A host (a CMS, a platform, a plain PHP application) enters the framework only through an adapter: a separate package that implements the framework's ports. The framework has no adapter directory and never names a host namespace or calls a host function. This page says what to implement and how to prove it with the conformance kit.

## What to implement

A port is a contract the framework calls, or whose result a host hands to the framework, and a host implements. Where a Symfony contract does the job, the port is that contract: the adapter promise then falls on the part a host really writes (the mail transport, the translator, the cache adapter, the HTTP client decorator, the session storage).

[`API-STABILITY.md`](../API-STABILITY.md#ports) holds the port matrix. It lists every contract, its class (A to E), its promise and the default the standalone composition binds:

| Class | What it means for an adapter |
|---|---|
| A | Common port. Implement it; the standalone default and every adapter implement the same contract. A conformance test is required. |
| B | Host-side port that no standalone default can cover (a host event bridge, a condition compiler, a host session storage). Implement it when the host has the concept. |
| B1, E | `@experimental`. Public and documented, but the shape waits on a second implementation: it may change in a MINOR. Do not build a product on one. |
| C | A service the standalone provides. The host already solves the matter: override it, or keep the default. |
| D | A concept both hosts have and the framework has no port for (the router, host CSRF attributes, settings screens). Keep your own, labelled "host-specific". |

Every port has a working default in the framework, or is on the short list of ports the composition or the host binds (the authenticator with its capability checker, the CSRF token verifier, the host session storage, the class B ports and the module and service loaders). An adapter supplies implementations, never product wiring, and never imports proprietary code.

Bind your implementations in your `BootstrapInterface::configure()`. The framework registers its own defaults after it, and every default is guarded: an id you already defined wins.

## Proving a port with the conformance kit

Each host piece has one abstract test class in a `Conformance` namespace of the concern it tests, shipped in the package itself (`autoload`, not `autoload-dev`). Your own test suite extends it and supplies a factory:

```php
use Middag\Framework\Filesystem\Conformance\FilesystemConformanceTestCase;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;

final class HostFilesystemTest extends FilesystemConformanceTestCase
{
    protected function createFilesystem(): FilesystemInterface
    {
        return new HostFilesystem($this->testRoot());
    }
}
```

The kit classes:

| Port | Kit class |
|---|---|
| Session storage | `Http\Session\Conformance\HostSessionStorageConformanceTestCase` |
| CSRF token verifier | `Http\Security\Conformance\CsrfTokenVerifierConformanceTestCase` |
| Authenticator and capability checker | `Http\Security\Conformance\AccessConformanceTestCase` (with `AccessInvariantConformanceTestCase` and `UnknownCapabilityDeniesConformanceTestCase`) |
| Mail transport | `Mail\Conformance\MailTransportConformanceTestCase` |
| HTTP client decorator | `Http\Client\Conformance\HttpClientDecoratorConformanceTestCase` |
| Cache adapter | `Cache\Conformance\CacheAdapterConformanceTestCase` |
| Translator and its probe | `Translation\Conformance\TranslatorConformanceTestCase` |
| Response emitter | `Http\Conformance\ResponseEmitterConformanceTestCase` |
| Connection and SQL dialect | `Database\Conformance\ConnectionDialectConformanceTestCase` |
| Config resolver | `Kernel\Conformance\ConfigResolverConformanceTestCase` |
| Filesystem | `Filesystem\Conformance\FilesystemConformanceTestCase` |
| Version tracker | `Database\Conformance\VersionTrackerConformanceTestCase` |
| User context resolver | `Bus\Conformance\UserContextResolverConformanceTestCase` |
| Maintenance gate | `Kernel\Conformance\MaintenanceGateConformanceTestCase` |
| Hookfile loader | `Kernel\Conformance\HookfileLoaderConformanceTestCase` |
| Host component context | `Kernel\Conformance\HostComponentContextConformanceTestCase` |
| Bootstrap | `Kernel\Conformance\BootstrapConformanceTestCase` |
| Host receiver | `Bus\Conformance\HostReceiverConformanceTestCase` |
| Host task failure | `Bus\Conformance\HostTaskFailureSemanticsConformanceTestCase` |
| Router surface | `Http\Routing\Conformance\RouterSignatureConformanceTestCase` |

Rules that hold for every kit class:

- It is `abstract`, extends `PHPUnit\Framework\TestCase`, and its clauses are `final public` methods marked `#[Test]`. A subclass cannot weaken a clause.
- You supply only `abstract protected function create...()` factories and a few `protected function supports...(): bool` methods that the class docblock lists. A capability method chooses between two assertions; it never skips a clause.
- A clause uses a unique random key, id or path per run. It never relies on an empty host store, and it never needs a global to be clean. Put host fixtures (a database reset, a per-test transaction) in your subclass `setUp()` or in the factory.
- PHPUnit is a `require-dev` of the framework and a `suggest` for you: add `phpunit/phpunit` to your own `require-dev`. A production install never loads a kit class.
- A MINOR of the framework adds new kit classes. It never adds a clause or an abstract factory to an existing one; that ships in a MAJOR. A PATCH may fix a clause that asserted the wrong thing.

Cut a release of the adapter only when your subclasses pass.

### The response emitter kit

The emitter clauses are about `header()` and `flush()`, which PHP ignores on the command line, so the kit starts a child `php -S` process. You supply `hostBootstrapFile()` (a PHP file that prepares your host in the child process) and `emitterExpression()` (a PHP expression that builds your emitter). The rules it checks: the first value of a header replaces what the host already sent and later values append, `Set-Cookie` always appends, the body goes out through `sendContent()`, nothing calls `fastcgi_finish_request()` or `flush()`, and with headers already sent the body still goes out.

## The router

The framework has no router interface. Each adapter keeps its own `RouterInterface`, `@api` of that adapter. The part every router shares is fixed by `RouterSignatureConformanceTestCase`:

```php
public function register(string $name, string $path, string $controller, string $method,
    array $requirements = [], array $methods = []): void;
public function generateUrl(string $route, array $parameters = [],
    int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): string;
public function getRoutes(): RouteCollection;
```

The router implements Symfony's `UrlGeneratorInterface`, so it also has `generate()`, `getContext()` and `setContext()`. An empty `$methods` list means any method (it is never translated to `GET`). Generation never returns an empty string: an unknown route throws `RouteNotFoundException`, a missing mandatory parameter throws `MissingMandatoryParametersException` and a parameter that fails its requirement throws `InvalidParameterException`. Your subclass supplies one factory, `createRouter()`, which returns a router with no route registered.

## Checks the framework runs on itself

The framework runs every kit class against its own defaults, or against a fixture where it has no default, and runs each one against a deliberately wrong host that it must reject: a kit that passes everything would prove nothing. A test also keeps the port matrix complete and the `@experimental` list closed.
