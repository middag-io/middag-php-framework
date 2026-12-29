<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime;

use DateTimeZone;
use Exception;
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Bus\Attribute\Delivery;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Http\Attribute\Cors;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\DependencyInjection\CsrfServices;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Kernel\ComponentIdentity;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\ContainerFactory;
use Middag\Framework\Kernel\Contract\BootFailurePolicyInterface;
use Middag\Framework\Kernel\Contract\MaintenanceGateInterface;
use Middag\Framework\Kernel\Loader\DiscoveryConditions;
use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Kernel\Module\ModuleLoader;
use Middag\Framework\Kernel\StartErrors;
use Middag\Framework\Logging\LogTrace;
use Middag\Framework\Logging\Redactor\ThrowableTextRedactor;
use Middag\Framework\Mail\MailDestination;
use Middag\Framework\Observability\ErrorReports;
use Middag\Framework\Runtime\Internal\ConsoleEntryPass;
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Middag\Framework\Runtime\Internal\StandaloneConsole;
use Middag\Framework\Runtime\Internal\StandaloneSecrets;
use Middag\Framework\Shared\Util\Environment;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use SensitiveParameter;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBag;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

/**
 * The standalone default composition (FW-025): one call assembles the
 * container, the HTTP kernel, the console and the listeners of an application that
 * runs without Moodle or WordPress, in a fixed order and with the framework's
 * security defaults.
 *
 * Options are typed named parameters of {@see self::create()}. There is no
 * options array, no builder and no setter, so an unknown option cannot exist,
 * and `debug`, `authenticator` and `accessDefault` must be written out.
 *
 * Listener order, fixed by the composition (higher runs first):
 *
 * - `kernel.request`: id of the request (1024), Inertia settings (384), trusted
 *   hosts and proxies (256), rate limit (252), Inertia shared props (251), CORS
 *   preflight (250), session (128), flash (120), router (32);
 * - `kernel.controller`: access gate with login, capability and CSRF (128),
 *   token share (118), route middleware (64);
 * - `kernel.response`: CORS headers, `XSRF-TOKEN` cookie (-100), security
 *   headers (-200), session cache control (-1000) and save (-1001);
 * - `kernel.terminate`: request-scoped services reset (-1024), end of the id of
 *   the request (-2048).
 *
 * Extension goes through `modules` and the project's `config/services.php`.
 *
 * @api
 */
final class StandaloneApp
{
    /** The default trusted header set, as Symfony's kernel. */
    public const int DEFAULT_TRUSTED_HEADERS = Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO;

    /** Proxy entries that are not addresses and trust whoever connects. */
    private const array UNSAFE_PROXIES = ['*', '**', 'REMOTE_ADDR'];

    /**
     * Two addresses of opposite halves of each family, IPv4-mapped IPv6
     * included: a list whose entries match both covers the whole family,
     * whatever its spelling (`/0`, `/00`, `::0/0`, `::ffff:0:0/96`) or split
     * (`0.0.0.0/1` with `128.0.0.0/1`).
     */
    private const array OPPOSITE_ADDRESSES = [
        ['0.0.0.1', '255.255.255.254'],
        ['::ffff:0.0.0.1', '::ffff:255.255.255.254'],
        ['::1', 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:fffe'],
    ];

    private ?Application $console = null;

    /**
     * @param array<string, string> $queuesThatLoseFailures outside prod only: there it is refused
     */
    private function __construct(
        private readonly ContainerInterface $container,
        private readonly HttpKernelInterface $kernel,
        private readonly array $queuesThatLoseFailures,
    ) {}

    /**
     * Build the application.
     *
     * @param string                                                                      $projectDir            absolute, existing directory with `src/` and a `composer.json` that maps it
     * @param AuthenticatorInterface|class-string<AuthenticatorInterface>|NoAuthenticator $authenticator         an instance, the class of one registered as an autowired service (`SessionAuthenticator::class`), or `NoAuthenticator::None` written out
     * @param bool                                                                        $debug                 whether an error shows its details; hidden by default, and true is refused in production
     * @param AccessDefault                                                               $accessDefault         a route with no mark asks for a login, by default; `Public` only with `NoAuthenticator::None`, where it has to be written out
     * @param null|string                                                                 $environment           `dev`, `test`, `prod` or an alias; null reads it from `MIDDAG_ENV` or `APP_ENV`, and nobody saying it is refused; a `MIDDAG_ENV`, `APP_ENV` or `PHPUNIT_TEST` signal that names another environment is refused
     * @param list<string>                                                                $trustedProxies        IPs, CIDR ranges or `PRIVATE_SUBNETS`; never a wildcard or `REMOTE_ADDR`
     * @param int                                                                         $trustedHeaders        a `Request::HEADER_*` bit set
     * @param list<string>                                                                $trustedHosts          host regexes; required when debug is false
     * @param list<class-string<AbstractModule>>                                          $modules               the closed module list
     * @param array<string, string|TransportOptions>                                      $transports            transport name => Messenger DSN, or a TransportOptions with the DSN, the transport options, the serializer, the retry strategy and a failure transport, as in Symfony's messenger configuration; empty handles every message in the request
     * @param null|string                                                                 $failureTransport      a key of `transports`; required with a durable transport, and not `sync://` for one in prod
     * @param array<class-string, Delivery>                                               $delivery              what happens with a lost delivery and the total time, by message class, for a type that the application cannot annotate with `#[Delivery]`
     * @param string                                                                      $scheduleTimezone      the time zone of a schedule that names none
     * @param null|ScheduleOptions                                                        $schedule              where the schedules keep their turn and their state; without it, `messenger:consume scheduler_<name>` is refused
     * @param null|string                                                                 $databaseUrl           the DBAL URL of the one connection
     * @param null|Cors                                                                   $cors                  global CORS response headers; never a preflight answer
     * @param null|RateLimitPolicy                                                        $rateLimit             on by default; null turns it off
     * @param null|InertiaConfiguration                                                   $inertia               the Inertia settings; null renders no Inertia page
     * @param null|string                                                                 $storageDirectory      absolute root of the default filesystem; null is `<projectDir>/var/storage`
     * @param int                                                                         $sessionLifetime       seconds from the login to the end of a session of `SessionAuthenticator`, even in use; 12 hours by default
     * @param null|string                                                                 $version               the version of the application, which each line of the log says; null writes `unknown`
     * @param null|BootFailurePolicyInterface                                             $failurePolicy         what happens when a module fails in `register()` or `boot()`; null stops the start
     * @param null|MaintenanceGateInterface                                               $maintenance           when it says so, every route answers 503 and `messenger:consume` takes no message; `new FileMaintenanceGate($path)` brings `maintenance:on` and `:off`; null has no maintenance
     * @param null|string                                                                 $maintenanceCapability who holds it, signed in, still uses the application during a maintenance; it needs `maintenance` and an authenticator
     * @param null|string                                                                 $mailSafeAddress       out of production, where every e-mail goes; null sends none; in production it has no effect
     *
     * @throws InvalidArgumentException|LogicException with a message that names the option
     */
    public static function create(
        string $projectDir,
        AuthenticatorInterface|NoAuthenticator|string $authenticator,
        bool $debug = false,
        AccessDefault $accessDefault = AccessDefault::RequireLogin,
        ?string $environment = null,
        SessionCookieOptions $cookie = new SessionCookieOptions(),
        FlashBagInterface $flashBag = new FlashBag(),
        array $trustedProxies = [],
        int $trustedHeaders = self::DEFAULT_TRUSTED_HEADERS,
        array $trustedHosts = [],
        ?ExceptionRendererInterface $renderer = null,
        ?LoggerInterface $logger = null,
        array $modules = [],
        array $transports = [],
        ?string $failureTransport = null,
        #[SensitiveParameter]
        ?string $databaseUrl = null,
        #[SensitiveParameter]
        string $mailerDsn = 'null://null',
        ?Cors $cors = null,
        ?RateLimitPolicy $rateLimit = new RateLimitPolicy(),
        SecurityHeaders $securityHeaders = new SecurityHeaders(),
        ?InertiaConfiguration $inertia = null,
        ?string $storageDirectory = null,
        array $delivery = [],
        string $scheduleTimezone = 'UTC',
        ?ScheduleOptions $schedule = null,
        int $sessionLifetime = SessionAuthenticator::DEFAULT_LIFETIME,
        ?string $version = null,
        ?BootFailurePolicyInterface $failurePolicy = null,
        ?MaintenanceGateInterface $maintenance = null,
        ?string $maintenanceCapability = null,
        #[SensitiveParameter]
        ?string $mailSafeAddress = null,
    ): self {
        // Every option is checked before the first error is thrown, so all of
        // them are told at once. An empty value counts as one not given.
        $errors = new StartErrors();
        $databaseUrl = '' === trim((string) $databaseUrl) ? null : $databaseUrl;
        $failureTransport = '' === trim((string) $failureTransport) ? null : $failureTransport;
        $trustedProxies = self::given($trustedProxies);
        $trustedHosts = self::given($trustedHosts);

        $projectDir = $errors->attempt(static fn (): string => self::projectDir($projectDir), '');
        $storageDirectory = $errors->attempt(static fn (): string => null === $storageDirectory ? StandaloneBootstrap::storageDirectory($projectDir) : self::storageDirectory($storageDirectory), '');
        $applicationId = '' === $projectDir ? '' : $errors->attempt(static fn (): string => self::applicationId($projectDir), '');
        $environment = $errors->attempt(static fn (): string => self::environment($environment), '');
        $resolved = (string) DiscoveryConditions::normalize($environment);
        $isProduction = Environment::ENV_PROD === $resolved && !DiscoveryConditions::isStaging($environment);
        self::checkEnvironment($errors, $resolved);
        $errors->attempt(static fn () => self::checkDebug($debug, $environment));

        $authenticated = !$authenticator instanceof NoAuthenticator;
        $authenticatorClass = $errors->attempt(static fn (): ?string => self::authenticatorClass($authenticator));
        $errors->attempt(static fn () => self::checkAccess($authenticated, $accessDefault));
        self::checkTrustedNetwork($errors, $debug, $trustedProxies, $trustedHosts);
        $errors->attempt(static fn () => self::checkCookie($debug, $cookie));
        $errors->attempt(static fn () => self::checkSessionLifetime($sessionLifetime));
        self::checkTransports($errors, $resolved, $transports, $failureTransport, $databaseUrl);
        $errors->attempt(static fn () => self::checkMailerDsn($mailerDsn));
        $safeMail = $errors->attempt(static fn (): MailDestination => MailDestination::only($mailSafeAddress), MailDestination::only(null));
        $errors->attempt(static fn () => self::checkScheduleTimezone($scheduleTimezone));

        $maintenanceCapability = '' === trim((string) $maintenanceCapability) ? null : $maintenanceCapability;
        $errors->attempt(static function () use ($maintenance, $maintenanceCapability, $authenticated): void {
            if (null !== $maintenanceCapability && (!$maintenance instanceof MaintenanceGateInterface || !$authenticated)) {
                throw new InvalidArgumentException('The "maintenanceCapability" option needs the "maintenance" option and an authenticator.');
            }
        });

        $moduleLoader = new ModuleLoader($modules);
        $moduleLoader->collect($errors);
        $errors->stop();

        $cookie = self::cookie($cookie, $applicationId);

        // Step 1: process-wide state, set once and identically on every boot.
        self::applyTrustedNetwork($trustedProxies, $trustedHeaders, $trustedHosts);
        self::applySessionIni($cookie);
        Environment::reportHostHint($environment);

        $parameters = [
            StandaloneBootstrap::PREFIX . 'cookie' => $cookie->toArray(),
            StandaloneBootstrap::PREFIX . 'security_headers' => $securityHeaders->toArray(),
            StandaloneBootstrap::PREFIX . 'rate_limit' => $rateLimit?->toArray(),
            StandaloneBootstrap::CSRF_ENABLED_PARAMETER => self::csrfEnabled($authenticated),
            CsrfServices::COOKIE_PATH_PARAMETER => $cookie->path,
            CsrfServices::COOKIE_SAMESITE_PARAMETER => $cookie->sameSite,
            CsrfServices::COOKIE_DOMAIN_PARAMETER => $cookie->domain,
            CsrfServices::COOKIE_SECURE_PARAMETER => $cookie->secure,
            CsrfServices::XSRF_COOKIE_NAME_PARAMETER => $cookie->xsrfCookieName,
            // A literal % in the path is escaped, so the container reads it as written.
            StandaloneBootstrap::STORAGE_DIRECTORY_PARAMETER => str_replace('%', '%%', $storageDirectory),
            StandaloneBootstrap::SESSION_LIFETIME_PARAMETER => $sessionLifetime,
            ComponentIdentity::PARAMETER => $applicationId,
            RecurringCommandPass::TIMEZONE_PARAMETER => $scheduleTimezone,
            LogTrace::VERSION_PARAMETER => str_replace('%', '%%', $version ?? LogTrace::UNKNOWN),
            // As the application says it: `staging` is not written as `prod`.
            LogTrace::ENVIRONMENT_PARAMETER => str_replace('%', '%%', $environment),
        ];

        $bootstrap = new StandaloneBootstrap(
            $projectDir,
            $resolved,
            $debug,
            $authenticated,
            $logger instanceof LoggerInterface,
            $moduleLoader,
            $parameters,
            $transports,
            $failureTransport,
            null !== $databaseUrl,
            $cors,
            $inertia instanceof InertiaConfiguration,
            \is_string($authenticator) ? $authenticatorClass : null,
            $delivery,
            $schedule instanceof ScheduleOptions,
            $maintenance instanceof MaintenanceGateInterface ? $maintenance::class : null,
            $maintenanceCapability,
        );

        // The key of the dump: every option except the object options set as
        // synthetic services (authenticator, renderer, logger, inertia and
        // flashBag; of the first four, only whether one was given). A DSN
        // enters only through the hash.
        $key = substr(hash('sha256', serialize([
            $parameters, $modules, $transports, $failureTransport, $delivery, $databaseUrl, $mailerDsn,
            $cors instanceof Cors ? get_object_vars($cors) : null, $inertia instanceof InertiaConfiguration, $schedule instanceof ScheduleOptions,
            $authenticated, $authenticatorClass, \is_string($authenticator), $logger instanceof LoggerInterface, $renderer instanceof ExceptionRendererInterface,
            $trustedProxies, $trustedHeaders, $trustedHosts,
            $maintenance instanceof MaintenanceGateInterface ? $maintenance::class : null, $maintenanceCapability,
        ])), 0, 16);

        $factory = new ContainerFactory($failurePolicy, cacheDirectory: StandaloneBootstrap::cacheDirectory($projectDir, $resolved) . '/container/' . $key, debug: $debug);

        $synthetics = [
            StandaloneSecrets::SERVICE_ID => new StandaloneSecrets($databaseUrl, $mailerDsn, array_map(
                static fn (string|TransportOptions $transport): string => $transport instanceof TransportOptions ? $transport->dsn : $transport,
                $transports,
            ), $isProduction ? MailDestination::everyone() : $safeMail),
            StandaloneBootstrap::FLASH_BAG_ID => $flashBag,
        ];

        if ($authenticator instanceof AuthenticatorInterface) {
            $synthetics[AuthenticatorInterface::class] = $authenticator;
        }

        if ($renderer instanceof ExceptionRendererInterface) {
            $synthetics[ExceptionRendererInterface::class] = $renderer;
        }

        if ($logger instanceof LoggerInterface) {
            $synthetics[StandaloneBootstrap::INNER_LOGGER_ID] = $logger;
        }

        if ($inertia instanceof InertiaConfiguration) {
            $synthetics[InertiaConfiguration::class] = $inertia;
        }

        if ($schedule instanceof ScheduleOptions) {
            $synthetics[ScheduleOptions::class] = $schedule;
        }

        if ($maintenance instanceof MaintenanceGateInterface) {
            $synthetics[StandaloneBootstrap::MAINTENANCE_GATE_ID] = $maintenance;
        }

        $definitions = [];

        foreach ($synthetics as $id => $instance) {
            $factory->addSynthetic($id, $instance);
            $definitions[$id] = $instance::class;
        }

        $container = $factory->build($bootstrap, $definitions, $projectDir);

        // Modules register and boot after the compile, in dependency order;
        // under one policy for a module that fails: by default it stops the
        // application. The enabled list
        // comes from the container, so a boot from the dump builds nothing.
        $enabledClasses = $container->getParameter(ModuleLoader::ENABLED_PARAMETER);
        $enabled = $moduleLoader->modulesOf(\is_array($enabledClasses) ? $enabledClasses : []);

        $reports = $container->get(ErrorReports::class);

        // Not at every request: when the container is compiled, and in console().
        if ($moduleLoader->compiled() && $reports instanceof ErrorReports) {
            $reports->warnWithoutDestination();
        }

        self::tellModulesOff($container, $moduleLoader->off());
        $factory->bootModules($factory->registerModules($enabled, $container));

        $kernel = $container->get(HttpKernelFactory::KERNEL_ID);

        if (!$kernel instanceof HttpKernelInterface) {
            throw new LogicException('The standalone container has no HTTP kernel.');
        }

        return new self($container, $kernel, self::queuesThatLoseFailures($transports, $failureTransport));
    }

    /**
     * Whether the CSRF step applies: always, because the composition owns a
     * session (FW-020, FW-021).
     */
    public static function csrfEnabled(bool $authenticator): bool
    {
        return AccessGate::csrfApplies($authenticator, true);
    }

    /**
     * Handle one request through the kernel, with exceptions turned into responses.
     */
    public function handle(Request $request): Response
    {
        return $this->kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, true);
    }

    /**
     * Run `kernel.terminate`, which resets the request-scoped services. A caller
     * of {@see self::handle()} calls it once per request.
     */
    public function terminate(Request $request, Response $response): void
    {
        if ($this->kernel instanceof TerminableInterface) {
            $this->kernel->terminate($request, $response);
        }
    }

    /**
     * Handle, send and terminate. The entry script builds the request from
     * the PHP globals, so no class of the framework reads them.
     */
    public function run(Request $request): void
    {
        $response = $this->handle($request);
        $response->send();
        $this->terminate($request, $response);
    }

    /**
     * The console application: the commands are services tagged
     * `console.command`, read through Symfony's container command loader.
     *
     * The container's event dispatcher drives it, as Symfony's
     * `FrameworkBundle` does, so `console.command`, `console.error`,
     * `console.terminate` and `console.signal` reach the listeners that
     * `ConsoleEvents::ALIASES` already lets `#[AsEventListener]` subscribe to
     * (see {@see EventDispatcherRegistrar}).
     *
     * A command called wrong ends with 2, and with no terminal every yes or no
     * question receives no, also when its default is yes.
     */
    public function console(): Application
    {
        if ($this->console instanceof Application) {
            return $this->console;
        }

        $dispatcher = $this->container->get(EventDispatcherRegistrar::SERVICE_ID);

        if (!$dispatcher instanceof EventDispatcherInterface) {
            throw new LogicException(sprintf('The service "%s" must be a Symfony event dispatcher: got %s.', EventDispatcherRegistrar::SERVICE_ID, get_debug_type($dispatcher)));
        }

        $errors = $this->container->get(StandaloneConsole::ERROR_REDACTOR_ID);
        $console = new StandaloneConsole('middag', $dispatcher, $errors instanceof ThrowableTextRedactor ? $errors : null);
        $loader = $this->container->get(ConsoleEntryPass::COMMAND_LOADER);

        if ($loader instanceof CommandLoaderInterface) {
            $console->setCommandLoader($loader);
        }

        $reports = $this->container->get(ErrorReports::class);

        if ($reports instanceof ErrorReports) {
            $reports->warnWithoutDestination();
        }

        $logger = $this->container->get(LoggerInterface::class);

        // The console runs the workers, so the notice is here, once, and not in each request.
        if ($logger instanceof LoggerInterface) {
            foreach ($this->queuesThatLoseFailures as $queue => $failure) {
                $logger->warning('The failed messages of the queue {queue} go to {failure}, which keeps none: one that fails again is lost. In prod this is refused.', ['queue' => $queue, 'failure' => $failure]);
            }
        }

        return $this->console = $console;
    }

    /**
     * The compiled container: only host entries and facade accessors are public.
     */
    public function container(): ContainerInterface
    {
        return $this->container;
    }

    private static function projectDir(string $projectDir): string
    {
        $real = realpath($projectDir);

        if ('' === $projectDir || !str_starts_with($projectDir, '/') && 1 !== preg_match('#^[A-Za-z]:[\\\/]#', $projectDir) || false === $real || !is_dir($real)) {
            throw new InvalidArgumentException(sprintf('The "projectDir" option must be an absolute, existing directory: got "%s".', $projectDir));
        }

        return $real;
    }

    /**
     * The application id: the `name` of the project's `composer.json`,
     * normalized by {@see ComponentIdentity::normalize()} (FW-015, Component
     * state). It names the session cookie, the cache pools and the default
     * CSRF token id.
     *
     * @throws InvalidArgumentException when the file or its `name` is missing, or the name leaves no id
     */
    private static function applicationId(string $projectDir): string
    {
        $file = $projectDir . '/composer.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $name = \is_array($data) ? ($data['name'] ?? null) : null;

        if (!\is_string($name) || '' === trim($name)) {
            throw new InvalidArgumentException(sprintf('The "composer.json" of the "projectDir" option "%s" has no "name": the application id comes from it.', $projectDir));
        }

        return ComponentIdentity::normalize($name);
    }

    /**
     * The cookie options with the name derived from the application id when
     * none was given.
     */
    private static function cookie(SessionCookieOptions $cookie, string $applicationId): SessionCookieOptions
    {
        if (null !== $cookie->name) {
            return $cookie;
        }

        return new SessionCookieOptions($applicationId . '_session', $cookie->lifetime, $cookie->path, $cookie->domain, $cookie->secure, $cookie->sameSite, $cookie->xsrfCookieName);
    }

    /**
     * The root of the default filesystem: an absolute path. It need not exist
     * yet; the filesystem creates it on the first write.
     */
    private static function storageDirectory(string $storageDirectory): string
    {
        if ('' === $storageDirectory || !str_starts_with($storageDirectory, '/') && 1 !== preg_match('#^[A-Za-z]:[\\\/]#', $storageDirectory)) {
            throw new InvalidArgumentException(sprintf('The "storageDirectory" option must be an absolute path: got "%s".', $storageDirectory));
        }

        return rtrim($storageDirectory, '/\\') ?: '/';
    }

    /**
     * Refuses a process whose environment signal names another environment
     * than the composition: the `PHPUNIT_TEST` constant, or `MIDDAG_ENV` or
     * `APP_ENV` from the process environment, `$_SERVER` or `$_ENV` (where a
     * dotenv loader writes them). The composition's environment decides the
     * container, the discovery and the test-services locator, so the two may
     * never disagree. Nothing is written: the host hint is reported once every
     * option passed.
     *
     * @throws InvalidArgumentException
     */
    private static function checkEnvironment(StartErrors $errors, string $resolved): void
    {
        foreach (self::environmentSignals() as $signal => $value) {
            $environment = DiscoveryConditions::normalize($value);

            if (null === $environment) {
                $errors->add(self::unknownSignal($signal));
            } elseif ('' !== $resolved && $environment !== $resolved) {
                $errors->add(new InvalidArgumentException(sprintf('The composition environment is "%s", but %s says "%s": make them agree, or unset the variable.', $resolved, $signal, $environment)));
            }
        }
    }

    /**
     * What the process says about the environment, by the name of who says it.
     *
     * @return array<string, string>
     */
    private static function environmentSignals(): array
    {
        $signals = \defined('PHPUNIT_TEST') && PHPUNIT_TEST ? ['PHPUNIT_TEST' => Environment::ENV_TEST] : [];

        foreach (['MIDDAG_ENV', 'APP_ENV'] as $name) {
            foreach ([getenv($name), $_SERVER[$name] ?? null, $_ENV[$name] ?? null] as $value) {
                if (\is_string($value) && '' !== $value) {
                    $signals[$name . '=' . $value] = $value;
                }
            }
        }

        return $signals;
    }

    /**
     * The environment as it was said: by the option, or by the process when
     * the option is not given. Nobody saying it is refused, because no value is
     * safe for everybody, and so is a name that nobody knows.
     *
     * @throws InvalidArgumentException
     */
    private static function environment(?string $environment): string
    {
        if (null !== $environment && '' !== trim($environment)) {
            return null !== DiscoveryConditions::normalize($environment) ? $environment
                : throw new InvalidArgumentException(sprintf('The "environment" option "%s" is not dev, test, prod or one of their aliases.', $environment));
        }

        foreach (self::environmentSignals() as $signal => $value) {
            return null !== DiscoveryConditions::normalize($value) ? $value : throw self::unknownSignal($signal);
        }

        throw new InvalidArgumentException('Nobody said the environment: pass the "environment" option (dev, test or prod), or set APP_ENV.');
    }

    private static function unknownSignal(string $signal): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf('%s is not the name of an environment: use dev, test, prod or one of their aliases, or unset the variable.', $signal));
    }

    /**
     * Production does not start with the details of an error on, whoever says
     * that it is the production: the option or a variable. A staging
     * environment is built as production and is not production.
     */
    private static function checkDebug(bool $debug, string $environment): void
    {
        if (!$debug) {
            return;
        }

        foreach ([$environment, ...array_values(self::environmentSignals())] as $said) {
            if (Environment::ENV_PROD === DiscoveryConditions::normalize($said) && !DiscoveryConditions::isStaging($said)) {
                throw new InvalidArgumentException('The "debug" option is true and the environment is "prod": production does not start with the details of an error on. Pass debug: false, or say the environment this is.');
            }
        }
    }

    /**
     * The class of the authenticator option, null for `NoAuthenticator::None`.
     * A class-string must name a concrete class that implements
     * {@see AuthenticatorInterface}.
     *
     * @return null|class-string<AuthenticatorInterface>
     */
    private static function authenticatorClass(AuthenticatorInterface|NoAuthenticator|string $authenticator): ?string
    {
        if ($authenticator instanceof NoAuthenticator) {
            return null;
        }

        if ($authenticator instanceof AuthenticatorInterface) {
            return $authenticator::class;
        }

        if (!class_exists($authenticator) || !is_subclass_of($authenticator, AuthenticatorInterface::class) || (new ReflectionClass($authenticator))->isAbstract()) {
            throw new InvalidArgumentException(sprintf('The "authenticator" option "%s" is not a concrete class that implements %s.', $authenticator, AuthenticatorInterface::class));
        }

        return $authenticator;
    }

    private static function checkAccess(bool $authenticated, AccessDefault $accessDefault): void
    {
        if (!$authenticated && AccessDefault::RequireLogin === $accessDefault) {
            throw new InvalidArgumentException('The "accessDefault" option is RequireLogin but "authenticator" is NoAuthenticator::None: nothing could log in. Pass AccessDefault::Public, which opens every route.');
        }

        if ($authenticated && AccessDefault::Public === $accessDefault) {
            throw new InvalidArgumentException('The "accessDefault" option is Public but an "authenticator" is given: every route without #[Auth] would stay open. Use AccessDefault::RequireLogin and #[Auth(login: false)] on public routes.');
        }
    }

    /**
     * @param list<string> $trustedProxies
     * @param list<string> $trustedHosts
     */
    private static function checkTrustedNetwork(StartErrors $errors, bool $debug, array $trustedProxies, array $trustedHosts): void
    {
        foreach ($trustedProxies as $proxy) {
            if (self::trustsWhoeverConnects($proxy)) {
                $errors->add(new InvalidArgumentException(sprintf('The "trustedProxies" option cannot hold "%s": it trusts whoever connects.', $proxy)));
            }
        }

        $trusted = array_values(array_filter($trustedProxies, static fn (string $proxy): bool => !self::trustsWhoeverConnects($proxy)));

        foreach (self::OPPOSITE_ADDRESSES as [$low, $high]) {
            if (IpUtils::checkIp($low, $trusted) && IpUtils::checkIp($high, $trusted)) {
                $errors->add(new InvalidArgumentException(sprintf('The "trustedProxies" option cannot hold "%s" together: they trust whoever connects.', implode('", "', $trusted))));
            }
        }

        if (!$debug && [] === $trustedHosts) {
            $errors->add(new InvalidArgumentException('The "trustedHosts" option is required when "debug" is false.'));
        }
    }

    /**
     * Whether a proxy entry trusts every client: a wildcard keyword, or a
     * range that holds two addresses of opposite halves of its family. The
     * list as a whole is checked the same way by the caller.
     */
    private static function trustsWhoeverConnects(string $proxy): bool
    {
        $entry = trim($proxy);

        if ($entry !== $proxy || \in_array(strtoupper($entry), self::UNSAFE_PROXIES, true)) {
            return true;
        }

        foreach (self::OPPOSITE_ADDRESSES as [$low, $high]) {
            if (IpUtils::checkIp($low, $entry) && IpUtils::checkIp($high, $entry)) {
                return true;
            }
        }

        return false;
    }

    private static function checkCookie(bool $debug, SessionCookieOptions $cookie): void
    {
        if (false === $cookie->secure && !$debug) {
            throw new InvalidArgumentException('The "cookie" option with secure: false is refused unless "debug" is true; use null to follow the request.');
        }
    }

    private static function checkMailerDsn(#[SensitiveParameter] string $mailerDsn): void
    {
        if ('' === trim($mailerDsn)) {
            throw new InvalidArgumentException('The "mailerDsn" option is empty: pass the DSN, or "null://null" to send nothing.');
        }
    }

    /**
     * One line, at the start that compiled the container. A warning, the lowest
     * level that a production log keeps by default.
     *
     * @param array<string, string> $off the reason of each module
     */
    private static function tellModulesOff(ContainerInterface $container, array $off): void
    {
        $logger = $off === [] ? null : $container->get(LoggerInterface::class);

        if ($logger instanceof LoggerInterface) {
            $logger->warning('[boot] Modules that are off: {modules}', ['modules' => implode('; ', array_map(static fn (string $name, string $why): string => $name . ' (' . $why . ')', array_keys($off), $off))]);
        }
    }

    /**
     * The entries of a list with the empty ones left out.
     *
     * @param list<string> $entries
     *
     * @return list<string>
     */
    private static function given(array $entries): array
    {
        return array_values(array_filter($entries, static fn (string $entry): bool => '' !== trim($entry)));
    }

    private static function checkScheduleTimezone(string $timezone): void
    {
        try {
            new DateTimeZone($timezone);
        } catch (Exception $exception) {
            throw new InvalidArgumentException(sprintf('The "scheduleTimezone" option is not a time zone: "%s".', $timezone), 0, $exception);
        }
    }

    private static function checkSessionLifetime(int $sessionLifetime): void
    {
        if ($sessionLifetime < 1) {
            throw new InvalidArgumentException('The "sessionLifetime" option must be at least one second.');
        }
    }

    /**
     * @param array<string, string|TransportOptions> $transports
     */
    private static function checkTransports(StartErrors $errors, string $environment, array $transports, ?string $failureTransport, ?string $databaseUrl): void
    {
        $durable = false;

        foreach ($transports as $name => $transport) {
            $dsn = $transport instanceof TransportOptions ? $transport->dsn : $transport;

            if ('' === trim($dsn)) {
                $errors->add(new InvalidArgumentException(sprintf('The "transports" option "%s" has an empty DSN.', $name)));

                continue;
            }

            if ($transport instanceof TransportOptions && null !== $transport->failureTransport && !\array_key_exists($transport->failureTransport, $transports)) {
                $errors->add(new InvalidArgumentException(sprintf('The failure transport "%s" of the "transports" option "%s" is not a key of "transports".', $transport->failureTransport, $name)));
            }

            if (str_starts_with($dsn, 'in-memory://') && Environment::ENV_PROD === $environment) {
                $errors->add(new InvalidArgumentException(sprintf('The "transports" option "%s" uses in-memory://, which loses every message in prod.', $name)));
            }

            if (str_starts_with($dsn, 'in-memory://') && self::serializesInMemory($dsn) && self::usesCommandSerializer($transport)) {
                $errors->add(new InvalidArgumentException(sprintf('The "transports" option "%s" uses in-memory:// with serialize, which the command serializer cannot acknowledge: it writes a closed list of stamps and TransportMessageIdStamp is not one of them, so the id the in-memory transport acks by is lost on the round trip. Drop serialize, or give the transport a serializer of its own.', $name)));
            }

            if (str_starts_with($dsn, DoctrineTransportFactory::SCHEME)) {
                if (null === $databaseUrl) {
                    $errors->add(new InvalidArgumentException(sprintf('The "transports" option "%s" uses doctrine:// and needs the "databaseUrl" option.', $name)));
                }

                $missing = DoctrineTransportFactory::isAvailable() ? null : DoctrineTransportFactory::PACKAGE . ' and ' . DoctrineTransportFactory::DBAL_PACKAGE;

                if (null !== $missing) {
                    $errors->add(new InvalidArgumentException(sprintf('The "transports" option "%s" uses doctrine://, which needs %s.', $name, $missing)));
                }
            }

            if (!str_starts_with($dsn, 'sync://') && !str_starts_with($dsn, 'in-memory://')) {
                $durable = true;
            }
        }

        if (null !== $failureTransport && !\array_key_exists($failureTransport, $transports)) {
            $errors->add(new InvalidArgumentException(sprintf('The "failureTransport" option "%s" is not a key of "transports".', $failureTransport)));
        }

        if ($durable && null === $failureTransport) {
            $errors->add(new InvalidArgumentException('The "failureTransport" option is required when a durable transport is configured.'));
        }

        if (Environment::ENV_PROD === $environment) {
            foreach (self::queuesThatLoseFailures($transports, $failureTransport) as $name => $failure) {
                $errors->add(new InvalidArgumentException(sprintf('The failure transport "%s" of the "transports" option "%s" uses sync://, which keeps no message: in prod a failed one is lost.', $failure, $name)));
            }
        }
    }

    /**
     * The queues that keep their work, and whose failed messages go to a place
     * that keeps nothing: `sync://` runs the message again on the spot, and
     * `in-memory://` ends with the process. A second failure loses the message.
     *
     * @param array<string, string|TransportOptions> $transports
     *
     * @return array<string, string> the queue, and its failure transport
     */
    private static function queuesThatLoseFailures(array $transports, ?string $failureTransport): array
    {
        $dsns = array_map(static fn (string|TransportOptions $transport): string => $transport instanceof TransportOptions ? $transport->dsn : $transport, $transports);
        $keepsNothing = static fn (string $dsn): bool => str_starts_with($dsn, 'sync://') || str_starts_with($dsn, 'in-memory://');
        $queues = [];

        foreach ($transports as $name => $transport) {
            $failure = ($transport instanceof TransportOptions ? $transport->failureTransport : null) ?? $failureTransport;

            if (null !== $failure && !$keepsNothing($dsns[$name]) && $keepsNothing($dsns[$failure] ?? '')) {
                $queues[$name] = $failure;
            }
        }

        return $queues;
    }

    /**
     * Whether an `in-memory://` DSN turns its serializer round trip on, read
     * the way `InMemoryTransportFactory` reads it, so every spelling the
     * factory accepts is seen here too.
     */
    private static function serializesInMemory(string $dsn): bool
    {
        $query = [];

        if ($queryAsString = strstr($dsn, '?')) {
            parse_str(ltrim($queryAsString, '?'), $query);
        }

        return filter_var($query['serialize'] ?? false, \FILTER_VALIDATE_BOOL);
    }

    /**
     * Whether a transport is serialized by {@see CommandSerializer}: the
     * default serializer is an alias of it, and a transport may also name it.
     */
    private static function usesCommandSerializer(string|TransportOptions $transport): bool
    {
        if (!$transport instanceof TransportOptions) {
            return true;
        }

        return TransportOptions::DEFAULT_SERIALIZER === $transport->serializer
            || CommandSerializer::class === $transport->serializer;
    }

    /**
     * Apply the trusted proxies and hosts once per process. A second
     * application with other values is refused; an empty current value counts
     * as unset, because the getters cannot tell the two apart.
     *
     * @param list<string> $trustedProxies
     * @param list<string> $trustedHosts
     */
    private static function applyTrustedNetwork(array $trustedProxies, int $trustedHeaders, array $trustedHosts): void
    {
        $currentProxies = Request::getTrustedProxies();
        $expectedProxies = [] === $trustedProxies ? [] : self::expandProxies($trustedProxies);

        if ([] !== $currentProxies && ($currentProxies !== $expectedProxies || Request::getTrustedHeaderSet() !== $trustedHeaders)) {
            throw new LogicException('Trusted proxies were already set in this process to other values; one process runs one standalone configuration.');
        }

        $currentHosts = Request::getTrustedHosts();
        $expectedHosts = array_map(static fn (string $host): string => sprintf('{%s}i', $host), $trustedHosts);

        if ([] !== $currentHosts && $currentHosts !== $expectedHosts) {
            throw new LogicException('Trusted hosts were already set in this process to other values; one process runs one standalone configuration.');
        }

        // `& 63` keeps the mask inside the six headers Symfony defines, and
        // turns the "every header" -1 into the same set of bits.
        Request::setTrustedProxies($trustedProxies, ([] === $trustedProxies ? -1 : $trustedHeaders) & 63);
        Request::setTrustedHosts($trustedHosts);
    }

    /**
     * @param list<string> $proxies
     *
     * @return list<string>
     */
    private static function expandProxies(array $proxies): array
    {
        $expanded = [];

        foreach ($proxies as $proxy) {
            if ('PRIVATE_SUBNETS' === $proxy) {
                array_push($expanded, ...IpUtils::PRIVATE_SUBNETS);

                continue;
            }

            $expanded[] = $proxy;
        }

        return $expanded;
    }

    /**
     * Layer the cookie options over the session ini; the session options
     * resolver never loosens a hardened value.
     */
    private static function applySessionIni(SessionCookieOptions $cookie): void
    {
        if (\PHP_SESSION_ACTIVE === session_status() || headers_sent()) {
            return;
        }

        ini_set('session.name', (string) $cookie->name);
        ini_set('session.cookie_lifetime', (string) $cookie->lifetime);
        ini_set('session.cookie_path', $cookie->path);
        ini_set('session.cookie_domain', $cookie->domain ?? '');
        ini_set('session.cookie_samesite', ucfirst($cookie->sameSite));
        ini_set('session.cookie_httponly', '1');

        if (true === $cookie->secure) {
            ini_set('session.cookie_secure', '1');
        }
    }
}
