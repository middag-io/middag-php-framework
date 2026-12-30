# Writing a host adapter

A host (a CMS, a platform, a plain PHP application) enters the framework only through an adapter: a separate package that implements the framework's ports. The framework has no adapter directory and never names a host namespace or calls a host function. This page says what to implement and how to prove it with the conformance kit.

## What to implement

A port is a contract the framework calls, or whose result a host hands to the framework, and a host implements. Where a Symfony contract does the job, the port is that contract: the adapter promise then falls on the part a host really writes (the mail transport, the translator, the cache adapter, the HTTP client decorator, the session storage).

[`API-STABILITY.md`](../API-STABILITY.md#ports) holds the port matrix. It lists every contract, its class (A to E), its promise and the default the standalone composition binds:

| Class | What it means for an adapter |
|---|---|
| A | Common port. Implement it; the standalone default and every adapter implement the same contract. A conformance test is required. |
| B | Host-side port that no standalone default can cover (a host event bridge, a condition compiler, a host session storage). Implement it when the host has the concept. |
| E | Asymmetric between hosts (the kernel's module and service loaders). `@api`, full promise; the contract states only what every host shares. |
| C | A service the standalone provides. The host already solves the matter: override it, or keep the default. |
| D | A concept both hosts have and the framework has no port for (the router, host CSRF attributes, settings screens). Keep your own, labelled "host-specific". |

The framework has no `@experimental` tier (FW-024, amendment of 2026-12-06): every port above is `@api`.

Every port has a working default in the framework, or is on the short list of ports the composition or the host binds (the authenticator with its capability checker, the CSRF token verifier, the host session storage, the class B ports and the module and service loaders). An adapter supplies implementations, never plugin wiring, and never imports proprietary code.

Bind your implementations in your `BootstrapInterface::configure()`. The framework registers its own defaults after it, and every default is guarded: an id you already defined wins.

## Proving a port with the conformance kit

Each host piece has one abstract test class in a `Conformance` namespace of the concern it tests, shipped in the package itself (`autoload`, not `autoload-dev`). Your own test suite extends it and supplies a factory:

```php
use Middag\Framework\Filesystem\Conformance\FilesystemConformanceTestCase;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;

final class HostFilesystemTest extends FilesystemConformanceTestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/host-fs-' . bin2hex(random_bytes(8));
        mkdir($this->root);
    }

    protected function createFilesystem(): FilesystemInterface
    {
        return new HostFilesystem($this->root);
    }
}
```

The kit gives no root of its own: the subclass owns its fixtures. `createFilesystem()` is the only abstract method of this class; each clause writes under a random directory of the root you hand over. Its docblock lists the methods that say what your store can do, such as `refusesATakenPathInOneStep()`.

The kit classes, with what each needs from you and the clauses it holds, are listed in the "Pieces" table of [FW-024](decisions/FW-024-ports-stability-and-conformance-kit.md), the one list of them; a test fails when a kit of `src` has no row there.

Rules that hold for every kit class:

- It is `abstract`, extends `PHPUnit\Framework\TestCase`, and its clauses are `final public` methods marked `#[Test]`. A subclass cannot weaken a clause.
- You supply only `abstract protected function create...()` factories and a few `protected function supports...(): bool` methods that the class docblock lists. A capability method chooses between two assertions; it never skips a clause.
- A clause uses a unique random key, id or path per run. It never relies on an empty host store, and it never needs a global to be clean. Put host fixtures (a database reset, a per-test transaction) in your subclass `setUp()` or in the factory.
- PHPUnit is a `require-dev` of the framework and a `suggest` for you: add `phpunit/phpunit` to your own `require-dev`. A production install never loads a kit class.
- A MINOR of the framework adds new kit classes. It never adds a clause or an abstract factory to an existing one; that ships in a MAJOR. A PATCH may fix a clause that asserted the wrong thing.

Cut a release of the adapter only when your subclasses pass.

### The response emitter kit

The emitter clauses are about `header()` and `flush()`, which PHP ignores on the command line, so the kit starts a child `php -S` process. You supply `hostBootstrapFile()` (a PHP file that prepares your host in the child process) and `emitterExpression()` (a PHP expression that builds your emitter). The rules it checks: the first value of a header replaces what the host already sent and later values append, `Set-Cookie` always appends, the body goes out through `sendContent()`, nothing calls `fastcgi_finish_request()` or `flush()`, and with headers already sent the body still goes out.

## Services are private by default

Every service the framework registers is private. A host reads a service by id (`$container->get()`) only when it is a host entry, and one compiler pass, `Kernel\Container\HostVisibilityPass`, is the only place that makes one public:

- a definition tagged `middag.host_entry` (the constant `HostVisibilityPass::HOST_ENTRY_TAG`);
- an id listed in the constructor, `new HostVisibilityPass(array $hostEntryIds = [])`. Symfony aliases carry no tags, so an alias a host reads by id is listed here. `KernelPasses::register()` passes its own list: the HTTP kernel, the request stack, the validator, `Psr\Log\LoggerInterface` and the module hook locator;
- a facade accessor registered by `FacadeSwapPass`.

A listed id that is not registered is skipped. To read one of your own services by id, tag its definition `middag.host_entry`; never call `setPublic(true)` yourself.

### Reading private services in a test

In the `test` environment (`Environment::getEnvironment()` returns `test`), `KernelPasses::register()` adds `Kernel\Container\TestServiceContainerPass`, which gives the container one more public id, `test.service_container` (`TestServiceContainerPass::ID`): a service locator of the private services that survive removal, as Symfony's `test.service_container`. A plugin or adapter test reads a private service through it, without tagging it a host entry:

```php
$mailer = $container->get(TestServiceContainerPass::ID)->get(MailerInterface::class);
```

A service that nothing injects is removed by the compile and is not in the locator; the locator keeps no service alive. In `dev` and `prod` the id does not exist. A module never registers the pass: its two phases run outside the module pass window, and the module loader refuses them.

The worker factory is a host entry: `middag.worker_factory` (`WorkerServices::FACTORY_ID`) is tagged, so a host cron or CLI script reads it by id to run the consumer. It is guarded: a host that registers its own id keeps it. See [The worker](worker.md).

## Container parameters

The framework reads these `middag.*` parameters when the container compiles. An adapter that builds its own `ContainerBuilder` sets the ones it needs before the compile:

| Parameter | What it sets |
|---|---|
| `middag.access_default` | The `AccessDefault` of the composition, which must agree with the authenticator (FW-020). |
| `middag.auth_challenge` | The `WWW-Authenticate` scheme of a JSON 401 (`Session` by default). |
| `middag.session.attributes_key`, `middag.session.flash_key`, `middag.session.errors_key`, `middag.session.csrf_namespace` | The plugin's own session keys (FW-021). |
| `middag.facade_base` | The component's facade base (`FacadeSwapPass::FACADE_BASE_PARAMETER`). `FacadeSwapPass` then refuses at the compile every facade class on another slot, the default one or another component's. The value must be an existing class that extends `AbstractFacade` and returns itself from `facadeSlot()`, or the build is refused with a message. `ContainerFactory::build()` sets it from its `$facadeBase`; the host that builds its own builder sets the parameter. Without it, no slot is checked. |

## Host hooks in the HTTP layer

### Requests without a host session

Bind your `HostSessionStorage` id in the parameter `middag.session.host_storage` (`AccessConfigurationPass::HOST_STORAGE_PARAMETER`). With it, `hostSessionActive()` gates the session listeners: when it returns `false` (a web service call, a CLI), `RequestSessionListener` attaches no session to the request and `FlashShareListener` neither reads nor consumes the flash, so nothing starts or saves a session in that request.

### Stateless CSRF hook

A host CSRF verifier extends `AbstractCsrfTokenVerifier`. When the parameter above is set, the container wiring calls `useHostSession()` on it once (a second call throws). A request with no host session open (a web service token, an application password) is then offered to your hook:

```php
protected function statelessRequestIsValid(Request $request, string $tokenId): ?bool;
```

Return `true` to accept, `false` to refuse, or `null` when it is not a stateless request of your host, and the token decides. The hook runs only after the safe-method and origin checks, and only with the storage set and the host session closed; the decision of when to consult it is private, so a host cannot widen it.

### Host login policy

Bind `Http\Security\Contract\HostLoginPolicyInterface` when your host can require a login on a route the framework sees as public, or keeps the page to return to after login in its own store:

```php
public function loginRequired(Request $request): bool;
public function rememberTarget(Request $request, string $localTarget): void;
```

`RouteAccessListener` reads it on every request. When the gate grants and `loginRequired()` returns `true`, the answer is the login refusal. Whenever a browser is sent to the login, `rememberTarget()` is called instead of the framework's own target path, but only when that path would have saved the target (a safe method and a local page): then `$localTarget` is the local page to return to. A refusal that does not save a target, such as a `POST`, never reaches the policy. Without a bound policy nothing changes.

## Personal data

A host with its own privacy tool stays in command. The adapter connects the places that the modules declare ([Data of a person](personal-data.md)) to that tool and offers no other way. It reads `Privacy\PersonalData` from the container by its class name, which is a host entry, and uses it place by place:

| Method | Use |
|---|---|
| `names()` | One entry of the host's tool for each place. No place is built. |
| `exportFrom($place, $person)` | The items of one place, read as you ask for them. For a host that works in pages, skip the items of the earlier pages and stop at the end of yours: the order does not change. |
| `exportPart($place, $person, $after)`, `erasePart($place, $person, $after)` | One part, for a tool that runs inside web requests. Ask again with the `next` of the answer until it is null. A part with no item may not be the last one. |
| `eraseFrom($place, $person)` | The answer of one place: what was erased, made anonymous, detached and kept, with the code of each reason, and what is gone by itself, with the days. |

- `$person` is the id of the account in the host. A tool that gives an e-mail finds the account first.
- A place that fails throws `PlaceFailedException`, with the name of the place and the class of the failure. Tell the host that the request failed, and never that it is done.
- The host, or the adapter, checks the permission. `PersonalData` checks nothing.

The messages that failed are a place of the adapter, because they are in the tables of the host. Implement `Privacy\Contract\StoredMessagesInterface`, which gives each message with its envelope, its time and how to remove it, and declare it before the container compiles with `StoredMessagesPlace::register($container, new Reference(YourMessages::class))`. **Read what is still in the queue first and what failed last**: a message that fails for good meanwhile would be in neither in the other order. `messages($after)` goes on after the message with that id. Read the table in pages by the id, also the rows that wait for their time, open each one with the serializer of its transport, and take none from a worker. Whose each message is, what leaves in the copy and what is erased are rules of the framework. Run `PersonalDataPlaceConformanceTestCase` over it twice: with messages of the person, and with messages that the person only sent.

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

The framework runs every kit class against its own defaults, or against a fixture where it has no default, and runs each one against a deliberately wrong host that it must reject: a kit that passes everything would prove nothing. A test also keeps the port matrix complete, and another fails if an `@experimental` tag appears in `src/`.
