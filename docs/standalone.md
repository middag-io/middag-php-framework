# Standalone application

An application that runs without Moodle or WordPress is composed by one class, `Middag\Framework\Runtime\StandaloneApp` (FW-025). This page builds one end to end: a page, login, a form that posts, a module, the console, a queue, and the settings for production. The complete example application of this guide lives in [`tests/Fixtures/App`](../tests/Fixtures/App), and the test suite serves it over PHP's built-in server.

## 1. Install

```bash
composer require "middag-io/framework:^2.0@RC"
```

The project needs a `composer.json` that maps `src/` (discovery reads the namespace from it), and a writable `var/` directory for the compiled container and the cache pools:

```json
{
    "minimum-stability": "rc",
    "prefer-stable": true,
    "autoload": {
        "psr-4": {
            "App\\": "src/"
        }
    }
}
```

```text
my-app/
├── bin/console
├── composer.json
├── config/services.php     optional: explicit definitions, they win over discovery
├── public/index.php
├── src/                    every class becomes an autowired service
└── var/                    compiled container and cache pools, not committed
```

## 2. The entry script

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

`authenticator` has no default: a call without it does not run. An error hides its details unless `debug` is true, and a route with no mark asks for a login unless `accessDefault` is `Public`, which goes only with `NoAuthenticator::None`. The environment has to be said too, with the option `environment` or with the variable `APP_ENV`: `dev`, `test` or `prod`. A name that nobody knows is refused, and so is `debug: true` in production. The options are typed named parameters, so a misspelled option is a PHP error at the call, never a guarantee that silently turns off. The entry script is the only place that reads the PHP globals.

A controller is any class under `src/` with Symfony's `#[Route]`:

```php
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

```bash
php -S 127.0.0.1:8000 public/index.php
```

Discovery registers every class of `src/` as an autowired service (except `Entity`, `Dto` and `Domain/Model` directories), the controller gets its tags from `#[Route]`, and the routes come from those controller services. Nothing scans a route directory.

## 3. What every response already has

Without a line of configuration:

- a session (cookie `<application id>_session`, the id coming from the `name` of your `composer.json`; always `HttpOnly`, `SameSite=Lax`, `Secure` when the request is secure);
- CSRF on every unsafe method (POST, PUT, PATCH, DELETE): a request without a valid token is a 403 with `csrf_token_mismatch`, with or without login. A visitor with no session who posts the form of a public page sends no token: the request has to come from the address of the application, or it is the same 403;
- `X-Content-Type-Options: nosniff`, `Content-Security-Policy: frame-ancestors 'self'`, `X-Frame-Options: SAMEORIGIN` and `Referrer-Policy`, plus HSTS on a secure request outside debug;
- a rate limit of 120 requests per minute per client IP, answered with 429 and `Retry-After`;
- an error page with no detail outside debug, in the framework's error envelope.

## 4. Forms that post

Every response of a visitor who has a session carries the `XSRF-TOKEN` cookie, which is not `HttpOnly` so the front end can read it. A visitor with no session, on a public page, gets no such cookie: the form is protected by the origin of the request (section 3). Send its value back in the `X-XSRF-TOKEN` header, or as the `_token` field of a form. A token from another origin is refused even when it is valid.

## 5. Login

Pass an authenticator and `AccessDefault::RequireLogin`. Every route without `#[Auth]` then requires login (a browser is redirected to the authenticator's `loginPath()`, an API call gets a 401); a public route says so with `#[Auth(login: false)]`. The pair `Public` with an authenticator fails, so nothing opens by omission.

```php
StandaloneApp::create(
    projectDir: dirname(__DIR__),
    environment: 'dev',
    debug: true,
    authenticator: new App\Security\TokenAuthenticator(),
    accessDefault: AccessDefault::RequireLogin,
);
```

```php
#[Route('/login', name: 'login', methods: ['GET', 'POST'])]
#[Auth(login: false)]
public function login(): Response { /* ... */ }

#[Route('/reports', name: 'reports')]
#[Auth(capabilities: ['reports.view'])]
public function reports(): Response { /* ... */ }
```

The authenticator implements `Middag\Framework\Http\Contract\AuthenticatorInterface`. Pass an instance, or pass a class and let the composition build it as a service. The framework's session authenticator needs the composition's own session and CSRF token storage, so it is always passed as a class:

```php
use Middag\Framework\Http\Auth\SessionAuthenticator;

StandaloneApp::create(
    projectDir: dirname(__DIR__),
    environment: 'dev',
    debug: true,
    authenticator: SessionAuthenticator::class,
    accessDefault: AccessDefault::RequireLogin,
);
```

```php
#[Route('/login', name: 'login_check', methods: ['POST'])]
#[Auth(login: false)]
public function check(Request $request, AuthenticatorInterface $authenticator, Users $users): Response
{
    $user = $users->verify($request->request->getString('email'), $request->request->getString('password'))
        ?? throw new AccessDeniedHttpException();
    $authenticator->login($user->id);   // migrates the session and rotates the CSRF token

    return new RedirectResponse('/');
}
```

The application checks the credentials; `login()` only records the id. After it, a token read before the login no longer validates: the response carries a fresh `XSRF-TOKEN` cookie. Without an authenticator (`NoAuthenticator::None`), a route that declares `#[Auth]` or a capability makes the boot fail, naming the class and the action.

### Say who has a capability

A route with `#[Auth(capabilities: ['reports.view'])]` needs to know which capabilities a person has. Only your application knows, so it writes the source:

```php
use Middag\Framework\Http\Contract\CapabilitySourceInterface;

final readonly class RoleCapabilities implements CapabilitySourceInterface
{
    public function __construct(private Roles $roles) {}

    public function capabilitiesOf(int|string $userId): array
    {
        return $this->roles->capabilitiesOf($userId);   // ['reports.view', ...], as they are now
    }
}
```

Then bind it in `config/services.php`:

```php
$container->services()
    ->set(CapabilitySourceInterface::class, App\Security\RoleCapabilities::class)
    ->autowire();
```

It is read once in each request that needs a capability, so one that was taken away stops at the next request. When the source throws, the request is refused with a 403 and the error goes to the log. A list given to `login()` is data for your screens, and grants nothing. An application that checks in another way binds its own `CapabilityCheckerInterface`, and needs no source. With a route that requires a capability and neither of the two, the application does not start, and the error says what to bind.

### When a session ends

A session ends 12 hours after the login, also while it is in use. The server checks it on each request, whatever the cookie says, and then clears the whole session. Say another time in seconds with `sessionLifetime`:

```php
StandaloneApp::create(
    // ...
    authenticator: SessionAuthenticator::class,
    sessionLifetime: 8 * 3600,
);
```

The option reaches `SessionAuthenticator`, also when an authenticator of your own wraps it as a service. An authenticator that keeps the session by itself checks its own time.

The server keeps each session under the hash of the value of the cookie, over the save handler of your PHP configuration (`session.save_handler` and `session.save_path`), so reading the store opens no session.

The record of a session that nobody closed is erased by the sweep of PHP, one day after its last use (or after `sessionLifetime`, when that is longer): the composition raises `session.gc_maxlifetime` to that value, and leaves a larger one as it is. Two things of the server count here:

- Applications that share one `session.save_path` share the sweep, and the smallest value erases for all. Give each application a directory of its own.
- Where `session.gc_probability` is 0, as in the packages of Debian and Ubuntu, PHP does not sweep and the system does it, with the value of `php.ini`. Set `session.gc_maxlifetime` there too, or sessions that are not in use end sooner.

### End every session of a person

Blocking an account does not close what is already open. `endAllSessions()` does: from the next request on, no session of that person that existed before is accepted.

```php
$authenticator->endAllSessions($user->id);                              // a person who left
$authenticator->endAllSessions($authenticator->id(), keepCurrent: true); // "sign out my other devices"
```

It needs `databaseUrl` and one table, so it is off until you turn it on. Create the table, in a command or a migration of yours:

```php
use Doctrine\DBAL\Connection;
use Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter;
use Middag\Framework\Database\Schema\SchemaAttributeReader;
use Middag\Framework\Http\Session\DatabaseSessionGenerationStore;

// $connection is the Doctrine\DBAL\Connection of the container; nothing happens when the table exists.
(new DbalSchemaBuilderAdapter($connection))->createTable((new SchemaAttributeReader())->read(DatabaseSessionGenerationStore::class));
```

Then bind the store in `config/services.php`:

```php
use Middag\Framework\Http\Contract\SessionGenerationStoreInterface;
use Middag\Framework\Http\Session\DatabaseSessionGenerationStore;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->services()
        ->set(SessionGenerationStoreInterface::class, DatabaseSessionGenerationStore::class)
        ->autowire();
};
```

Each request with a logged-in session then reads one row, and a request that cannot read it fails instead of letting the person in. Sessions that are already open stay valid until the first ending. Without the store, `endAllSessions()` throws and says what to bind. In a console command or a worker, where there is no session, inject `SessionGenerationStoreInterface` and call `advance($userId)`: it ends the same sessions. API tokens and other credentials are not sessions; revoke them too.

## 6. Modules

A module groups controllers, services, hooks, a container extension and compiler passes, like a Symfony bundle. List the classes in `modules`; nothing scans for modules.

```php
use Middag\Framework\Kernel\Module\AbstractModule;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;

final class ReportsModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'reports';

    protected const REQUIRES = ['accounts'];

    protected const HOOKS = [ReportsHooks::class];

    public function getContainerExtension(): ?ExtensionInterface
    {
        return new ReportsExtension();
    }

    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new ReportsPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 50);
    }
}
```

```php
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Contract\HookRegisterInterface;

final class ReportsHooks implements HookRegisterInterface
{
    public function __construct(private readonly ReportIndex $index) {}

    public function register(HookManagerInterface $hooks): void
    {
        $hooks->addAction('accounts.user_deleted', $this->index->forgetUser(...));
    }
}
```

```php
StandaloneApp::create(/* ... */, modules: [AccountsModule::class, ReportsModule::class]);
```

The module's directory is discovered once, like `src/`, so its controllers answer and its services autowire. Modules are ordered by `REQUIRES`; a missing dependency, a duplicate or a cycle fails the boot. A compiler pass that tags services for the framework (controllers, message handlers, recurring commands) uses a priority from 11 to 99. After the compile, each module's `register()` and `boot()` run in order, and a module that fails there stops the application. Hooks are the hook registers a module lists in `protected const HOOKS`; each runs once per boot and receives the hook manager, and a module never runs a register it does not list. A disabled module, a module whose dependency is disabled and a module class that is not listed bring no route, command, service or hook. Two module classes in one namespace fail the boot.

A module that somebody else wrote does not have to stop your application. Say which ones they are, and one that fails is left off, with the modules that need it, and a `critical` line in the log says whose it was. A module of yours still stops the start. Add `isolateOurs: true` to leave off yours too.

```php
use Middag\Framework\Kernel\Bootstrap\BootIsolateFailurePolicy;

StandaloneApp::create(
    /* ... */,
    modules: [AccountsModule::class, ReportsModule::class],
    failurePolicy: new BootIsolateFailurePolicy($logger, thirdParty: [ReportsModule::class]),
);
```

A module that keeps data of a person declares where, so one step exports or erases it: see [Data of a person](personal-data.md).

## 7. The console

```php
#!/usr/bin/env php
<?php
// bin/console

declare(strict_types=1);

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;

require dirname(__DIR__) . '/vendor/autoload.php';

exit(StandaloneApp::create(
    projectDir: dirname(__DIR__),
    environment: 'prod',
    debug: false,
    authenticator: NoAuthenticator::None,
    accessDefault: AccessDefault::Public,
    trustedHosts: ['^localhost$'],
)->console()->run());
```

The console lists Symfony's own Messenger and Scheduler commands (`messenger:consume`, `messenger:failed:show`, `messenger:failed:retry`, `messenger:failed:remove`, `messenger:setup-transports`, `messenger:stats`, `messenger:stop-workers`, `debug:scheduler`), the framework's commands, and any class with `#[AsCommand]` under `src/` or in a module. Build the console with the same options as the web entry, so both read one container.

A command called wrong ends with 2, and one that fails while it works ends with 1. With no terminal, as in a schedule, a yes or no question receives no, and the command ends with 3 instead of 0: give it an option that confirms, `--yes` or `--force`, and the console names it. `messenger:failed:retry <id>` asks a question with three answers, and follows the same rule: it repeats nothing without `--force`.

## 8. A queue

Messages go where `#[AsMessage(transport:)]` says; a message with no transport is handled in the request. A durable queue uses the database:

```php
StandaloneApp::create(
    /* ... */
    databaseUrl: 'pdo-sqlite:///' . dirname(__DIR__) . '/var/app.sqlite',
    transports: ['async' => 'doctrine://default?table_name=queue', 'failed' => 'doctrine://default?queue_name=failed'],
    failureTransport: 'failed',
);
```

It needs `doctrine/dbal` and `symfony/doctrine-messenger`. The queue table and the domain tables share the one connection, which the framework's `ConnectionAdapterInterface` also uses. Create the tables with `bin/console messenger:setup-transports`, then run the worker:

```bash
bin/console messenger:consume async
```

A durable transport needs a `failureTransport`, and `in-memory://` is refused in `prod` because it loses every message at the end of the process. So is `sync://` as the failure transport of a queue: it keeps no message. Retry and the failure transport are Symfony's.

## 9. Production

```php
StandaloneApp::create(
    projectDir: dirname(__DIR__),
    environment: 'prod',
    debug: false,
    authenticator: new App\Security\TokenAuthenticator(),
    accessDefault: AccessDefault::RequireLogin,
    trustedHosts: ['^app\.example\.com$'],
    trustedProxies: ['10.0.0.0/8'],
    mailerDsn: getenv('MAILER_DSN') ?: 'null://null',
    logger: $monolog,
    version: '1.4.0',
)->run(Request::createFromGlobals());
```

- `environment: 'staging'` builds the same application as `prod`, and `Environment::isProduction()` answers false there. Ask it before you charge somebody.
- Out of production, every e-mail goes to `mailSafeAddress`, and to nobody else. Without it nothing is sent, and the log says it.
- `sendmail://` and `native://` send by a program of the same machine, and Symfony waits for it with no limit of time. When the program goes on running and does not answer, the request or the worker stops there. Put the limit in the command, here of 60 seconds:

  ```
  sendmail://default?command=timeout%2060%20/usr/sbin/sendmail%20-t%20-i
  ```

  For `native://`, put it in `php.ini`: `sendmail_path = "timeout 60 /usr/sbin/sendmail -t -i"`. It also changes the `mail()` of PHP. The system needs the program `timeout`, which Debian and Alpine have. `smtp://` has a limit already, the `default_socket_timeout` of PHP.

  - **Use `-t`, and not `-bs`,** which is what `sendmail://default` runs. `-t` starts one program for each message. The one of `-bs` stays open between messages, and the limit counts from its start, and not from each message: it ends the program while a worker still uses it, and the next message fails.
  - **Choose a limit well above the time that the program takes.** When the limit stops a program that had already taken the message, the send fails here and the e-mail may leave all the same. A queue then tries again, and the person receives it twice.
- `trustedHosts` is required when `debug` is false: an untrusted `Host` header is a 400.
- `trustedProxies` takes explicit IPs, CIDR ranges or `PRIVATE_SUBNETS`; a wildcard, `REMOTE_ADDR` or a range that covers a whole address family (any `/0`) is refused. Behind a trusted proxy, `X-Forwarded-Proto` makes `isSecure()` true, and the cookie gets `Secure`; from anyone else the header is ignored.
- In production, a request that came in clear goes to the same address over https: 301 for a read, 308 for the rest. The browser is also told to remember it for one year (`Strict-Transport-Security`). What the server in front has to do:
  - when it ends TLS and speaks HTTP to PHP, it sets `X-Forwarded-Proto` itself, in place of what the client sent, and its address is in `trustedProxies`. Without the two, every request looks like one in clear, and the redirect repeats. In nginx: `proxy_set_header X-Forwarded-Proto $scheme;`;
  - when PHP receives the request by FastCGI from the server that ends TLS, it passes `HTTPS`. In nginx: `fastcgi_param HTTPS $https if_not_empty;`;
  - a check of health that asks by `http://`, inside the network, receives a 301. Send `X-Forwarded-Proto: https` with it, from a trusted address.
- `securityHeaders: new SecurityHeaders(redirectToHttps: false)` turns the redirect off, where the server in front already does it. Begin with a short `hstsMaxAge`, such as 300, when you are not sure that every page answers over https: a browser does not forget before the time ends.
- The injected logger is wrapped in the redacting logger: a `password`, a `token` or another secret in a record's context or message never reaches it.
- Each request has an id. It is in the answer (`X-Request-Id`), in the lines of the log, in the messages that the request sends, also while a worker handles them, and in the calls of the HTTP client. To show it on a page of error, inject `Middag\Framework\Observability\RequestId` and read `current()`.
- Each line of the log ends with a field `_trace`: the id, the `version` and the `environment` you passed, and the name of the event. The event is the message when it is a name in `snake_case`, as in `$logger->info('order_created', ['orderId' => $id])`, or the field `event` beside a sentence; any other line has `library_message`. With `version`, the line `version_started` (level `warning`) marks each change of version.
- The field `_trace` also says who acted, as `actorId`, from the moment the application knows the person: on a page that asks for a login, from the check of the access on. When a person acts as another one, `actorId` is who acts and `onBehalfOfId` is the other person; bind your own `UserContextResolverInterface`, whose `getImpersonation()` says so. Both are ids of your application: an id that is an e-mail or has a space is left out. A line about the work of a message has the person who sent it. Writing a line never opens a session.
- To investigate in production, turn on the detailed log of one part, for up to 60 minutes: `bin/console middag:log:debug app --minutes=30`. It turns itself off, and `--off` does it before. `app` is the default logger, which otherwise writes from `warning` up; a channel of `LoggerFactory` is turned on by the name of its module. The state is in `cache.app`, so run the command with the user of the web server, on each server that has a cache of its own. An injected logger keeps its own level.
- To send the unexpected errors to a tool, bind it to `Middag\Framework\Observability\Contract\ErrorReporterInterface` in `config/services.php`; `SentryErrorReporter` is ready for `sentry/sentry`. It is told of each answer of 500 or more, each command that failed and each queued work that is not tried again, with `code`, `requestId`, `version` and `environment`, and with the secrets hidden. The start warns when Sentry has no DSN. The tool can add the full address and the headers of the request by itself: filter them in its own configuration.
- The `X-Request-Id` that arrives with a request is ignored. To keep the one of a system of yours beside the id, as `externalRequestId`, list its address in `config/services.php`: `$container->parameters()->set('middag.request_id.trusted_callers', ['10.0.3.0/24'])`.
- The e-mail and the phone of a person are hidden by the name of the field (`email`, `e-mail`, `phone_number`, `mobile`, `telefone`, `celular`). A national document is hidden only when you say which: bind the redactor in `config/services.php` with the names of the fields and, for the number inside a text, with how it is written:

  ```php
  $container->services()->set(SecretRedactorInterface::class, DefaultSecretRedactor::class)
      ->args([['member_card'], ['/\b\d{3}-\d{4}\b/']]);
  ```
- A field that throws while it is written (`JsonSerializable`, `__toString()`) is `[unreadable]` in the line. The rest of the line is written, and the code that logged goes on.
- The compiled container is dumped under `var/cache/prod/container/`. Pass `version`, with a value that changes at every deploy, and each version has a dump of its own: the new code never starts from the container of the old one. Without it, clear `var/cache/prod` on every deploy; any change of an option already selects a new dump.
- `rateLimit: new RateLimitPolicy(limit: 600)` changes the limit, `rateLimit: null` turns it off.

## 10. Testing the application

Build the application with `environment: 'test'` and call `handle()` and `terminate()`: the session is the in-memory mock storage there, and the application cache is an array. Outside `test`, a request handled on the CLI is refused, because one session would be shared by every request of the process.

```php
$app = StandaloneApp::create(
    projectDir: __DIR__ . '/..',
    environment: 'dev',
    debug: true,
    authenticator: NoAuthenticator::None,
    accessDefault: AccessDefault::Public,
    environment: 'test',
);

$request = Request::create('/');
$response = $app->handle($request);
$app->terminate($request, $response);
```

The rules of every option, the fixed order of the listeners and what the composition leaves out are in [API-STABILITY.md, Standalone composition](../API-STABILITY.md#standalone-composition).
