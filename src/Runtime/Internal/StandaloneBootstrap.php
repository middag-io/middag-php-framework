<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime\Internal;

use Doctrine\DBAL\Connection as DbalConnection;
use LogicException;
use Middag\Framework\Bus\Attribute\Delivery;
use Middag\Framework\Bus\Contract\RecurringTurnInterface;
use Middag\Framework\Bus\Contract\RecurringTurnStoreInterface;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\DependencyInjection\MessengerConsoleCommands;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\DependencyInjection\UserContextMiddlewarePass;
use Middag\Framework\Bus\Middleware\LeftTransactionMiddleware;
use Middag\Framework\Bus\Schedule\CacheTurnStore;
use Middag\Framework\Bus\Schedule\QueuedTurns;
use Middag\Framework\Bus\Schedule\ScheduleTurns;
use Middag\Framework\Bus\Transport\ScheduleTransportFactory;
use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Cache\Internal\OpenTransaction;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\Framework\Database\Internal\DbalTransactionConnectionAdapter;
use Middag\Framework\Database\Internal\DbalTransactionManager;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Filesystem\LocalFilesystem;
use Middag\Framework\Http\Attribute\Cors;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Auth\SessionCapabilityChecker;
use Middag\Framework\Http\Client\RequestIdHttpClient;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Contract\CapabilitySourceInterface;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\DependencyInjection\AccessConfigurationPass;
use Middag\Framework\Http\EventListener\CorsListener;
use Middag\Framework\Http\EventListener\HttpsRedirectListener;
use Middag\Framework\Http\EventListener\MaintenanceListener;
use Middag\Framework\Http\EventListener\RateLimitListener;
use Middag\Framework\Http\EventListener\SecurityHeadersListener;
use Middag\Framework\Http\HttpClientFactory;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Session\SessionTarget;
use Middag\Framework\Kernel\Bootstrap\EnvConfigResolver;
use Middag\Framework\Kernel\Bootstrap\FileMaintenanceGate;
use Middag\Framework\Kernel\Bootstrap\MaintenanceStop;
use Middag\Framework\Kernel\Bootstrap\NullMaintenanceGate;
use Middag\Framework\Kernel\ComponentIdentity;
use Middag\Framework\Kernel\Container\ControllerLocatorPass;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\Framework\Kernel\Contract\MaintenanceGateInterface;
use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Kernel\Module\ModuleLoader;
use Middag\Framework\Kernel\ServiceDiscovery;
use Middag\Framework\Logging\Console\DebugLogCommand;
use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\DebugSwitch;
use Middag\Framework\Logging\FailSafeLogger;
use Middag\Framework\Logging\Handler\DebugSwitchHandler;
use Middag\Framework\Logging\LogTrace;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\Redactor\ThrowableTextRedactor;
use Middag\Framework\Logging\TraceLogger;
use Middag\Framework\Mail\MailDestination;
use Middag\Framework\Observability\RequestId;
use Middag\Framework\Runtime\Container\GuaranteesPass;
use Middag\Framework\Runtime\Container\RouteTablePass;
use Middag\Framework\Runtime\ScheduleOptions;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Security\Contract\SignatureVerifierInterface;
use Middag\Framework\Security\HmacSignatureVerifier;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Level;
use Monolog\Logger;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\DependencyInjection\AddConsoleCommandPass;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\EventListener\ValidateRequestListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mailer\Transport\TransportInterface as MailerTransportInterface;
use Symfony\Component\Messenger\Command\SetupTransportsCommand;
use Symfony\Component\Messenger\Command\StatsCommand;
use Symfony\Component\Messenger\Command\StopWorkersCommand;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The definitions of {@see StandaloneApp}, given to
 * the container factory as its bootstrap. It holds only scalars and value
 * objects, so the compiled container stays dumpable, and it runs only when the
 * container is compiled: everything that must happen on every boot lives in
 * `StandaloneApp::create()`.
 *
 * It runs after discovery and the project's `config/services.php`, so a
 * replaceable default (cache, logger, HTTP client, mailer transport,
 * database connection, URL generator) is registered only when the project
 * has not defined its id: the project's definition wins, as in Symfony,
 * where the application's configuration loads after the bundles'.
 *
 * @internal
 */
final readonly class StandaloneBootstrap implements BootstrapInterface
{
    /** Prefix of the composition's own service ids. */
    public const string PREFIX = 'middag.standalone.';

    public const string INNER_LOGGER_ID = self::PREFIX . 'logger.inner';

    public const string FLASH_BAG_ID = self::PREFIX . 'flash_bag';

    public const string RATE_LIMITER_ID = self::PREFIX . 'rate_limiter';

    public const string RATE_LIMITER_POOL_ID = self::PREFIX . 'rate_limiter.pool';

    public const string RATE_LIMITER_PRUNE_COMMAND_ID = self::PREFIX . 'rate_limiter.prune_command';

    public const string CSRF_ENABLED_PARAMETER = self::PREFIX . 'csrf_enabled';

    /** The parameter holding the root of the default filesystem (the `storageDirectory` option). */
    public const string STORAGE_DIRECTORY_PARAMETER = self::PREFIX . 'storage_directory';

    /** The parameter holding the seconds a session lasts after the login (the `sessionLifetime` option). */
    public const string SESSION_LIFETIME_PARAMETER = self::PREFIX . 'session_lifetime';

    /** The id of the maintenance gate that the application gave. */
    public const string MAINTENANCE_GATE_ID = self::PREFIX . 'maintenance_gate';

    /** The directory under the project that holds the cache and other runtime files. */
    public const string VAR_DIRECTORY = 'var';

    /**
     * @param array<string, mixed>                      $parameters         the scalar parameters of the composition, written as they are
     * @param array<string, string|TransportOptions>    $transports         transport name => DSN or options
     * @param null|class-string<AuthenticatorInterface> $authenticatorClass the authenticator given as a class, registered here as an autowired service
     * @param array<class-string, Delivery>             $delivery           what the application says about the delivery of a type
     * @param bool                                      $schedule           whether the application says where its schedules keep their turn
     * @param null|class-string                         $maintenance        the class of the maintenance gate the application gave
     */
    public function __construct(
        private string $projectDir,
        private string $environment,
        private bool $debug,
        private bool $authenticated,
        private bool $injectedLogger,
        private ModuleLoader $moduleLoader,
        private array $parameters,
        private array $transports,
        private ?string $failureTransport,
        private bool $database,
        private ?Cors $cors,
        private bool $inertia,
        private ?string $authenticatorClass = null,
        private array $delivery = [],
        private bool $schedule = false,
        private ?string $maintenance = null,
        private ?string $maintenanceCapability = null,
    ) {}

    public function configure(ContainerBuilder $builder): void
    {
        foreach ($this->parameters as $name => $value) {
            $builder->setParameter($name, $value);
        }

        $builder->setParameter('kernel.debug', $this->debug);
        $builder->setParameter('kernel.environment', $this->environment);
        $builder->setParameter('kernel.project_dir', $this->projectDir);
        $builder->setParameter('kernel.cache_dir', $this->cacheDir());
        $builder->setParameter(AccessConfigurationPass::DEFAULT_PARAMETER, ($this->authenticated ? AccessDefault::RequireLogin : AccessDefault::Public)->name);

        $this->registerAuthenticator($builder);
        $this->registerCache($builder);
        $this->registerLogger($builder);
        $this->registerSession($builder);
        $this->registerAccess($builder);
        $this->registerListeners($builder);
        $this->registerInfrastructure($builder);
        $this->registerMessenger($builder);
        $this->registerConsole($builder);
        $this->registerRoutes($builder);
        $this->registerEntityTypes($builder);
        $this->registerMaintenance($builder);
        $this->registerPorts($builder);
        $this->discoverModules($builder);
        $this->moduleLoader->applyTo($builder);

        // Last in its types. A module pass cannot drop a guarantee: the
        // module window refuses a late one. A late pass from the project's
        // config/services.php is checked only for the guaranteed listeners,
        // not for the CSRF verifier or the HTTP client and logger chains.
        GuaranteesPass::register($builder, $this->inertia);

        if (!$this->inertia) {
            // The kernel services are registered after this method, so the
            // listener without a configuration leaves at compile time.
            $builder->addCompilerPass(new class implements CompilerPassInterface {
                public function process(ContainerBuilder $container): void
                {
                    $container->removeDefinition(HttpKernelFactory::INERTIA_REQUEST_LISTENER_ID);
                    $container->removeDefinition(HttpKernelFactory::INERTIA_RESETTER_ID);
                }
            }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 1024);

            return;
        }

        // The settings first, and the providers of shared props, which may read
        // the database, only after the limit of requests (252).
        $builder->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                // Removed by the project: the guarantees pass names it.
                if (!$container->hasDefinition(HttpKernelFactory::INERTIA_REQUEST_LISTENER_ID)) {
                    return;
                }

                $definition = $container->getDefinition(HttpKernelFactory::INERTIA_REQUEST_LISTENER_ID);
                $tags = array_filter(
                    $definition->getTag('kernel.event_listener'),
                    static fn (array $tag): bool => KernelEvents::REQUEST !== ($tag['event'] ?? null),
                );
                $tags[] = ['event' => KernelEvents::REQUEST, 'method' => 'onSettings', 'priority' => 384];
                $tags[] = ['event' => KernelEvents::REQUEST, 'method' => 'onSharedProps', 'priority' => 251];
                $definition->clearTag('kernel.event_listener');

                foreach ($tags as $tag) {
                    $definition->addTag('kernel.event_listener', $tag);
                }
            }
        }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 1024);
    }

    public function platform(): string
    {
        return 'standalone';
    }

    public function getProjectRoot(): string
    {
        return $this->projectDir;
    }

    public function getOptions(): array
    {
        return [];
    }

    /**
     * The namespace of an application cache pool: the application id, then a
     * hash seeded by the project directory and the environment, as Symfony
     * seeds `cache.prefix.seed` with the project directory: two applications
     * on one machine never share entries, and the id names the owner.
     */
    public static function cacheNamespace(string $applicationId, string $projectDir, string $environment, string $pool): string
    {
        return $applicationId . '-' . substr(ContainerBuilder::hash($projectDir . '|' . $environment . '|' . $pool), 0, 10);
    }

    /**
     * The cache directory of an environment: `<projectDir>/var/cache/<environment>`.
     */
    public static function cacheDirectory(string $projectDir, string $environment): string
    {
        return implode('/', [$projectDir, self::VAR_DIRECTORY, 'cache', $environment]);
    }

    /**
     * The root of the default filesystem: `<projectDir>/var/storage`.
     */
    public static function storageDirectory(string $projectDir): string
    {
        return implode('/', [$projectDir, self::VAR_DIRECTORY, 'storage']);
    }

    /**
     * The application id the composition set (FW-015, Component state).
     */
    private function applicationId(): string
    {
        $id = $this->parameters[ComponentIdentity::PARAMETER] ?? null;

        return \is_string($id) && '' !== $id ? $id : throw new LogicException('The standalone composition sets no application id.');
    }

    private function cacheDir(): string
    {
        return self::cacheDirectory($this->projectDir, $this->environment);
    }

    private function registerCache(ContainerBuilder $builder): void
    {
        if (!$builder->has(CacheBindings::SERVICE_ID)) {
            $builder->setDefinition(CacheBindings::SERVICE_ID, CacheBindings::defaultPool($this->cacheDir(), $this->environment, self::cacheNamespace($this->applicationId(), $this->projectDir, $this->environment, 'app')));
        }

        // The limiter counts across requests and workers in every environment,
        // tests included: a per-process pool would forget the count.
        $builder->register(self::RATE_LIMITER_POOL_ID, FilesystemAdapter::class)
            ->setArguments([self::cacheNamespace($this->applicationId(), $this->projectDir, $this->environment, 'rate_limiter'), 0, $this->cacheDir() . '/pools/rate_limiter']);
        $builder->register(self::RATE_LIMITER_PRUNE_COMMAND_ID, RateLimiterPruneCommand::class)
            ->setArguments([new Reference(self::RATE_LIMITER_POOL_ID)])
            ->addTag('console.command', ['command' => RateLimiterPruneCommand::NAME]);
    }

    /**
     * The logger chain, from the inside out: the injected or default Monolog
     * logger, then {@see TraceLogger}, which adds the id of the request, then
     * {@see RedactingLogger}, then {@see FailSafeLogger}: no service stops
     * because a line could not be written.
     *
     * A `LoggerInterface` the project's `config/services.php` defines is the
     * inner logger: the project's definition wins, and it is still redacted.
     *
     * @throws LogicException when both the `logger` option and the project define the logger
     */
    private function registerLogger(ContainerBuilder $builder): void
    {
        if ($builder->hasAlias(LoggerInterface::class)) {
            $this->refuseTwoLoggers();
            $builder->setAlias(self::INNER_LOGGER_ID, (string) $builder->getAlias(LoggerInterface::class));
            $builder->removeAlias(LoggerInterface::class);
        } elseif ($builder->hasDefinition(LoggerInterface::class)) {
            $this->refuseTwoLoggers();
            $builder->setDefinition(self::INNER_LOGGER_ID, $builder->getDefinition(LoggerInterface::class));
            $builder->removeDefinition(LoggerInterface::class);
        } elseif (!$this->injectedLogger) {
            $builder->setParameter(DebugLogCommand::APP_PARAMETER, true);
            $builder->register(self::INNER_LOGGER_ID, Logger::class)
                ->setArguments(['app', [new Definition(DebugSwitchHandler::class, [
                    new Definition(ErrorLogHandler::class, [ErrorLogHandler::OPERATING_SYSTEM, Level::Debug]),
                    new Reference(DebugSwitch::class),
                    DebugSwitch::APP,
                    $this->debug ? Level::Debug : Level::Warning,
                ])]]);
        }

        if (!$builder->has(SecretRedactorInterface::class)) {
            $builder->register(DefaultSecretRedactor::class, DefaultSecretRedactor::class);
            $builder->setAlias(SecretRedactorInterface::class, DefaultSecretRedactor::class);
        }

        $builder->register(StandaloneConsole::ERROR_REDACTOR_ID, ThrowableTextRedactor::class)
            ->setArguments([new Reference(SecretRedactorInterface::class)])
            ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);

        $builder->register(LoggerInterface::class, FailSafeLogger::class)
            ->setArguments([new Definition(RedactingLogger::class, [
                new Definition(TraceLogger::class, [new Reference(self::INNER_LOGGER_ID), new Reference(LogTrace::class)]),
                new Reference(SecretRedactorInterface::class),
            ])]);

        if ($builder->hasParameter(LogTrace::VERSION_PARAMETER) && LogTrace::UNKNOWN !== $builder->getParameter(LogTrace::VERSION_PARAMETER)) {
            $builder->register(self::PREFIX . 'listener.version_mark', VersionMarkListener::class)
                ->setArguments([new Reference(CacheBindings::SERVICE_ID), new Reference(LoggerInterface::class), '%' . LogTrace::VERSION_PARAMETER . '%'])
                ->addTag('kernel.event_subscriber');
        }
    }

    private function refuseTwoLoggers(): void
    {
        if ($this->injectedLogger) {
            throw new LogicException(sprintf('The "logger" option and the project\'s config/services.php both define %s; keep one.', LoggerInterface::class));
        }
    }

    private function registerSession(ContainerBuilder $builder): void
    {
        $cookie = $builder->getParameter(self::PREFIX . 'cookie');
        \assert(\is_array($cookie));

        // A cookie option of SameSite=None (which needs secure: true) must
        // stand in the session cookie as it does in the XSRF-TOKEN cookie.
        HttpKernelFactory::registerSession($builder, SessionTarget::Standalone, [
            'environment' => $this->environment,
            'allow_same_site_none' => Cookie::SAMESITE_NONE === $cookie['same_site'],
            'lifetime' => $builder->getParameter(self::SESSION_LIFETIME_PARAMETER),
        ]);

        // The flash bag given as an option, a synthetic service, is the session's bag.
        $builder->setAlias(HttpKernelFactory::SESSION_FLASH_BAG_ID, self::FLASH_BAG_ID);
    }

    /**
     * An authenticator given as a class is one private, autowired service,
     * reached as `AuthenticatorInterface` and as its class: its session and
     * CSRF token storage are the composition's own (`SessionInterface`,
     * `ClearableTokenStorageInterface`). Registered first, so every later step
     * sees an authenticator bound; when the discovery of `src/` registers the
     * same class, its definition replaces this one under the same id, so there
     * is still one instance.
     */
    private function registerAuthenticator(ContainerBuilder $builder): void
    {
        if (null !== $this->authenticatorClass) {
            $builder->register($this->authenticatorClass, $this->authenticatorClass)
                ->setAutowired(true);

            $builder->setAlias(AuthenticatorInterface::class, $this->authenticatorClass);
        }

        // Also the one that the project defines for an authenticator of its own
        // to wrap: the option holds unless the definition says another time.
        foreach ($builder->getDefinitions() as $id => $definition) {
            $arguments = $definition->getArguments();

            // The lifetime by name, or as the seventh argument.
            if (SessionAuthenticator::class === ($definition->getClass() ?? $id) && !isset($arguments['$lifetime']) && !isset($arguments[6])) {
                $definition->setArgument('$lifetime', '%' . self::SESSION_LIFETIME_PARAMETER . '%');
            }
        }
    }

    /**
     * The checker reads the capabilities from the source the application binds.
     * {@see AccessConfigurationPass} stops the compile when a route needs it
     * and there is none.
     */
    private function registerAccess(ContainerBuilder $builder): void
    {
        if ($this->authenticated && !$builder->has(CapabilityCheckerInterface::class)) {
            $builder->register(SessionCapabilityChecker::class, SessionCapabilityChecker::class)
                ->setArguments([
                    new Reference(AuthenticatorInterface::class),
                    new Reference(CapabilitySourceInterface::class),
                    new Reference(RequestStack::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                ]);
            $builder->setAlias(CapabilityCheckerInterface::class, SessionCapabilityChecker::class);
        }
    }

    private function registerListeners(ContainerBuilder $builder): void
    {
        // Symfony's host and proxy validation at 256: an untrusted Host is a 400.
        $builder->register('validate_request_listener', ValidateRequestListener::class)
            ->addTag('kernel.event_subscriber');

        $headers = $builder->getParameter(self::PREFIX . 'security_headers');
        \assert(\is_array($headers));

        $builder->register(self::PREFIX . 'listener.security_headers', SecurityHeadersListener::class)
            ->setArguments([$headers['frame_ancestors'], $headers['referrer_policy'], $headers['hsts_max_age'], '%kernel.debug%'])
            ->addTag('kernel.event_listener', ['event' => 'kernel.response', 'method' => '__invoke', 'priority' => -200]);

        if ($headers['redirect_to_https'] ?? 'prod' === $this->environment) {
            // After the request id and the debug mark, before the rate limit and CORS.
            $builder->register(self::PREFIX . 'listener.https_redirect', HttpsRedirectListener::class)
                ->addTag('kernel.event_listener', ['event' => 'kernel.request', 'method' => '__invoke', 'priority' => 300]);
        }

        $rate = $builder->getParameter(self::PREFIX . 'rate_limit');

        if (\is_array($rate)) {
            $builder->register(self::RATE_LIMITER_ID, RateLimiterFactory::class)
                ->setFactory([RateLimitListener::class, 'createFactory'])
                ->setArguments([$rate['limit'], $rate['interval'], new Reference(self::RATE_LIMITER_POOL_ID)]);
            $builder->register(self::PREFIX . 'listener.rate_limit', RateLimitListener::class)
                ->setArguments([new Reference(self::RATE_LIMITER_ID)])
                ->addTag('kernel.event_listener', ['event' => 'kernel.request', 'method' => '__invoke', 'priority' => 252]);
        }

        if ($this->cors instanceof Cors) {
            $builder->register(CorsListener::GLOBAL_POLICY_ID, Cors::class)->setArguments([
                $this->cors->origins,
                $this->cors->methods,
                $this->cors->headers,
                $this->cors->credentials,
                $this->cors->exposeHeaders,
                $this->cors->maxAge,
            ]);
        }
    }

    private function registerInfrastructure(ContainerBuilder $builder): void
    {
        // The guarded client of FW-023: GuardedHttpClient over HttpClient::create().
        if (!$builder->has(HttpClientInterface::class)) {
            $builder->register(HttpClientInterface::class, RequestIdHttpClient::class)
                ->setArguments([
                    (new Definition(HttpClientInterface::class))->setFactory([HttpClientFactory::class, 'create']),
                    new Reference(RequestId::class),
                ]);
        }

        if (!$builder->has(MailDestination::class)) {
            $builder->register(MailDestination::class, MailDestination::class)
                ->setFactory([new Reference(StandaloneSecrets::SERVICE_ID), 'mailDestination']);
        }

        if (!$builder->has(MailerTransportInterface::class)) {
            $builder->register(MailerTransportInterface::class, MailerTransportInterface::class)
                ->setFactory([new Reference(StandaloneSecrets::SERVICE_ID), 'mailerTransport'])
                ->setArguments([
                    new Reference('event_dispatcher', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                    new Reference(LoggerInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                ]);
        }

        if (!$this->database) {
            return;
        }

        if (!$builder->has(DbalConnection::class)) {
            $builder->register(DbalConnection::class, DbalConnection::class)
                ->setFactory([new Reference(StandaloneSecrets::SERVICE_ID), 'connection']);
        }

        // The framework's adapter over the native PDO of the same connection,
        // whose transaction DBAL opens: one connection, one transaction scope.
        if (!$builder->has(ConnectionAdapterInterface::class)) {
            $builder->register(DbalTransactionConnectionAdapter::class, DbalTransactionConnectionAdapter::class)
                ->setArguments([new Reference(DbalConnection::class), new Reference(AfterCommitQueue::class), new Reference(LoggerInterface::class)]);
            $builder->setAlias(ConnectionAdapterInterface::class, DbalTransactionConnectionAdapter::class);
            $builder->register(AfterCommitQueue::class, AfterCommitQueue::class)
                ->setArguments([new Reference(LoggerInterface::class)]);

            // How the cache knows that a transaction is open, also one opened by hand.
            $builder->register(OpenTransaction::class, OpenTransaction::class)
                ->setArguments([new ServiceClosureArgument(new Reference(AfterCommitQueue::class)), new ServiceClosureArgument(new Reference(DbalConnection::class))]);

            // Over this adapter only: a connection of the application brings its own manager.
            if (!$builder->has(TransactionManagerInterface::class)) {
                $builder->register(TransactionManagerInterface::class, DbalTransactionManager::class)
                    ->setArguments([new Reference(DbalConnection::class), new Reference(DbalTransactionConnectionAdapter::class), new Reference(AfterCommitQueue::class)]);
            }
        }
    }

    /**
     * Next to the handler of every bus: a transaction that a handling leaves open
     * is undone before the next message.
     */
    private function guardTheTransactionOfAHandling(ContainerBuilder $builder): void
    {
        $builder->register('messenger.middleware.left_transaction', LeftTransactionMiddleware::class)
            ->setArguments([new Reference(DbalConnection::class), new Reference(LoggerInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE)]);

        foreach (array_keys($builder->findTaggedServiceIds('messenger.bus')) as $busId) {
            $middleware = [];

            foreach ((array) $builder->getParameter($busId . '.middleware') as $entry) {
                if (is_array($entry) && 'handle_message' === ($entry['id'] ?? null)) {
                    $middleware[] = ['id' => 'left_transaction'];
                }

                $middleware[] = $entry;
            }

            $builder->setParameter($busId . '.middleware', $middleware);
        }
    }

    private function registerMessenger(ContainerBuilder $builder): void
    {
        MessengerDefinitions::register($builder);

        // The schedules of this composition: with no host, the turn of each one
        // is kept where the application says, and without that they do not start.
        if ($this->schedule) {
            $builder->register(ScheduleTurns::class, ScheduleTurns::class)
                ->setFactory([StandaloneSchedule::class, 'turns'])
                ->setArguments([new Reference(ScheduleOptions::class), new Reference(ClockInterface::class), '%' . ComponentIdentity::PARAMETER . '%']);
            $builder->setAlias(RecurringTurnInterface::class, ScheduleTurns::class);
            $builder->register(RecurringTurnStoreInterface::class, CacheTurnStore::class)
                ->setFactory([StandaloneSchedule::class, 'queuedTurns'])
                ->setArguments([new Reference(ScheduleOptions::class), '%' . ComponentIdentity::PARAMETER . '%']);
        }

        $builder->getDefinition('scheduler.messenger_transport_factory')
            ->setClass(ScheduleTransportFactory::class)
            ->addArgument(new Reference(ScheduleTurns::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE))
            ->addArgument(new Reference(LoggerInterface::class))
            ->addArgument(new Reference(QueuedTurns::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE));

        $transports = [];

        foreach ($this->transports as $name => $transport) {
            $transports[$name] = $transport instanceof TransportOptions ? $transport : new TransportOptions($transport);
        }

        MessengerConfigurator::configure($builder, new MessengerOptions($transports, $this->failureTransport, delivery: $this->delivery));

        if ($this->database) {
            $this->guardTheTransactionOfAHandling($builder);
        }

        // The DSN reaches the transport from the synthetic secrets service on
        // every boot, never as a definition argument, so the dumped container
        // holds no DSN. A DSN that references an environment variable or a
        // container parameter (`%env(MESSENGER_DSN)%`, `%queue_dsn%`) stays a
        // definition argument, resolved by the container as before: the dump
        // holds the reference, not its value. The serializer stays the third
        // argument, where MessageRoutingPass reads it (FW-008).
        foreach ($transports as $name => $transport) {
            $definition = $builder->getDefinition('messenger.transport.' . $name);
            $factory = $definition->getFactory();

            if ($this->referencesTheContainer($name, $transport->dsn) || !\is_array($factory) || !$factory[0] instanceof Reference || 'messenger.transport_factory' !== (string) $factory[0]) {
                continue;
            }

            [, $options, $serializer] = $definition->getArguments();
            $definition
                ->setFactory([new Reference(StandaloneSecrets::SERVICE_ID), 'messengerTransport'])
                ->setArguments([$name, $options, $serializer, $factory[0]]);
        }
    }

    /**
     * Whether the DSN names an environment variable or a container parameter,
     * read from left to right with the grammar of the container's parameter
     * bag (`%%|%name%`): `%%` is a literal percent sign, and `%name%` or
     * `%env(NAME)%` a reference. A DSN with a reference is the reference
     * alone, or a literal scheme followed by one reference
     * (`redis://%env(REDIS)%`); any other literal text beside a reference,
     * such as a user and password, would be written into the dump, so it is
     * refused. So is a lone `%` that the container would read as the start of
     * a reference (`p%40ss%21`), which would otherwise fail later naming a
     * piece of the DSN.
     *
     * @throws LogicException when a reference stands beside other literal text
     */
    private function referencesTheContainer(string $name, string $dsn): bool
    {
        preg_match_all('/%%|%([^%\s]+)%/', $dsn, $tokens);

        if ([] === array_filter($tokens[1], static fn (string $reference): bool => '' !== $reference)) {
            return false;
        }

        if (1 !== preg_match('/^(?:[A-Za-z][A-Za-z0-9+.-]*:\/\/)?%[^%\s]+%$/', $dsn)) {
            throw new LogicException(\sprintf(
                'The DSN of the transport "%s" (%s) puts literal text beside what the container reads as an environment variable or a parameter, and the dumped container would hold it. Write a literal percent sign of the DSN, such as one of a percent-encoding, as `%%%%`; give the whole DSN as one reference (`%%env(NAME)%%`), or a literal scheme followed by one reference (`redis://%%env(NAME)%%`).',
                $name,
                1 === preg_match('/^([A-Za-z][A-Za-z0-9+.-]*):\/\//', $dsn, $scheme) ? 'scheme "' . $scheme[1] . '"' : 'no scheme',
            ));
        }

        return true;
    }

    private function registerConsole(ContainerBuilder $builder): void
    {
        $builder->registerForAutoconfiguration(Command::class)->addTag('console.command');

        // The Messenger commands FW-008 does not define, under FrameworkBundle's
        // ids, which MessengerPass fills with the transport names.
        $receivers = new Reference(MessengerDefinitions::RECEIVER_LOCATOR);
        $builder->register('console.command.messenger_setup_transports', SetupTransportsCommand::class)
            ->setArguments([$receivers, []])
            ->addTag('console.command');
        $builder->register('console.command.messenger_stats', StatsCommand::class)
            ->setArguments([$receivers, []])
            ->addTag('console.command');
        $builder->register('console.command.messenger_stop_workers', StopWorkersCommand::class)
            ->setArguments([new Reference(CacheBindings::SERVICE_ID)])
            ->addTag('console.command');

        // Between the facade swap (-8) and the visibility pass (-16), so the
        // loader exists and is tagged before it is published.
        $builder->addCompilerPass(new AddConsoleCommandPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -10);
        $builder->addCompilerPass(new ConsoleEntryPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -12);
    }

    /**
     * Nothing without a gate. With one, the pages and the worker stand down
     * during its maintenance; the other commands go on.
     */
    private function registerMaintenance(ContainerBuilder $builder): void
    {
        if (null === $this->maintenance) {
            return;
        }

        $gate = new Reference(self::MAINTENANCE_GATE_ID);
        $logger = new Reference(LoggerInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE);
        $builder->setAlias(MaintenanceGateInterface::class, self::MAINTENANCE_GATE_ID);
        $builder->register(MaintenanceStop::class, MaintenanceStop::class)->setArguments([$gate, $logger]);

        $capability = null !== $this->maintenanceCapability;
        $builder->register(self::PREFIX . 'listener.maintenance', MaintenanceListener::class)
            ->setArguments([
                new Reference(MaintenanceStop::class),
                new Reference(ExceptionRendererInterface::class),
                $this->authenticated ? new Reference(AuthenticatorInterface::class) : null,
                $capability ? new Reference(HttpKernelFactory::ACCESS_GATE_ID) : null,
                $this->maintenanceCapability,
                $logger,
            ])
            // After the access gate (128) and before the route middleware (64).
            ->addTag('kernel.event_listener', ['event' => 'kernel.controller', 'method' => '__invoke', 'priority' => 96]);

        $builder->getDefinition(MessengerConsoleCommands::CONSUME)
            ->addMethodCall('standDownDuring', [new Reference(MaintenanceStop::class)]);

        if (is_a($this->maintenance, FileMaintenanceGate::class, true)) {
            foreach (['on' => MaintenanceOnCommand::class, 'off' => MaintenanceOffCommand::class] as $name => $command) {
                $builder->register($command, $command)
                    ->setArguments([$gate, $logger])
                    ->addTag('console.command', ['command' => 'maintenance:' . $name]);
            }
        }
    }

    private function registerRoutes(ContainerBuilder $builder): void
    {
        $builder->register(RouteCollection::class, RouteCollection::class)
            ->setFactory([RouteCollectionFactory::class, 'create'])
            ->setArguments([
                new Reference(ControllerLocatorPass::LOCATOR_ID),
                '%' . ControllerLocatorPass::CLASSES_PARAMETER . '%',
                $this->environment,
            ]);
        $builder->addCompilerPass(new RouteTablePass($this->environment), PassConfig::TYPE_BEFORE_OPTIMIZATION, RouteTablePass::PRIORITY);

        // Symfony's generator over the compiled routes and the request context
        // RouterListener fills from the current request, as FrameworkBundle's
        // router: AbstractController::generateUrl() and redirectToRoute() read it.
        if (!$builder->has(UrlGeneratorInterface::class)) {
            $builder->register(UrlGeneratorInterface::class, UrlGenerator::class)
                ->setArguments([
                    new Reference(RouteCollection::class),
                    new Reference(RequestContext::class),
                    new Reference(LoggerInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                ]);
        }
    }

    /**
     * The standalone defaults of the ports the ADRs promise one for (FW-024
     * class A and C, the matrix in API-STABILITY "Ports"), each only when the
     * project has not bound it. The hook manager of FW-007 comes from
     * `FrameworkDefaults`, as for every host. A port without a promised
     * default is left to {@see UnboundPortPass}.
     */
    private function registerPorts(ContainerBuilder $builder): void
    {
        $defaults = [
            ConfigResolverInterface::class => new Definition(EnvConfigResolver::class),
            MaintenanceGateInterface::class => new Definition(NullMaintenanceGate::class),
            FilesystemInterface::class => new Definition(LocalFilesystem::class, ['%' . self::STORAGE_DIRECTORY_PARAMETER . '%']),
            SignatureVerifierInterface::class => (new Definition(HmacSignatureVerifier::class))
                ->setArgument('$clock', new Reference(ClockInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE)),
        ];

        // With an authenticator, the bus asks the session who is acting
        // (FW-008, "Who stamps the user context"); without one, the null
        // resolver of FrameworkDefaults stays.
        if ($this->authenticated) {
            $defaults[UserContextResolverInterface::class] = new Definition(StandaloneUserContextResolver::class, [
                new Reference(RequestStack::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                new ServiceClosureArgument(new Reference(AuthenticatorInterface::class)),
                // The frame of the message being handled, when the bus has one.
                new Reference(UserContextMiddlewarePass::FRAME_ID, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]);
        }

        foreach ($defaults as $port => $definition) {
            if (!$builder->has($port)) {
                $builder->setDefinition($port, $definition);
            }
        }

        $builder->addCompilerPass(new UnboundPortPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, UnboundPortPass::PRIORITY);
    }

    /**
     * The entity types of the discovered classes fill the registry at compile
     * time, so the composition needs no configurator for them.
     */
    private function registerEntityTypes(ContainerBuilder $builder): void
    {
        EntityTypePass::autoconfigure($builder);
        $builder->addCompilerPass(new EntityTypePass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, EntityTypePass::PRIORITY);
    }

    /**
     * The one discovery over the directories of the enabled modules: each
     * directory outside the project's `src/` (already discovered) is
     * registered once. Then the definitions a module that is not enabled owns
     * are removed, so it brings no route, command, service or hook.
     */
    private function discoverModules(ContainerBuilder $builder): void
    {
        $source = realpath($this->projectDir . '/src') ?: $this->projectDir . '/src';
        $seen = [];

        foreach ($this->moduleLoader->enabled() as $module) {
            $reflection = new ReflectionClass($module);
            $directory = \dirname((string) $reflection->getFileName());
            $real = realpath($directory) ?: $directory;

            if (str_starts_with($real . '/', $source . '/') || isset($seen[$real])) {
                continue;
            }

            $seen[$real] = true;
            ServiceDiscovery::register($builder, \dirname($real), $reflection->getNamespaceName(), sourceDirectory: basename($real));
        }

        $this->removeUnownedDefinitions($builder);
    }

    /**
     * A class belongs to the module with the deepest namespace that contains
     * it. Remove each definition, and each alias to it, whose class belongs to
     * a module that is not enabled.
     */
    private function removeUnownedDefinitions(ContainerBuilder $builder): void
    {
        $enabled = [];

        foreach ($this->moduleLoader->enabled() as $module) {
            $enabled[$module::class] = true;
        }

        $owners = [];

        foreach ($this->moduleLoader->getDefinitions() as $row) {
            $owners[$row['class']] = $this->namespaceOf($row['class']);
        }

        // A module class the discovery found but the list does not name owns
        // its namespace too, and is not enabled: it does not load.
        foreach ($builder->getDefinitions() as $definition) {
            $class = $definition->getClass();

            if (null !== $class && !isset($owners[$class]) && class_exists($class) && is_subclass_of($class, AbstractModule::class)) {
                $owners[$class] = $this->namespaceOf($class);
            }
        }

        $this->refuseSharedNamespaces($owners);

        $removed = [];

        foreach ($builder->getDefinitions() as $id => $definition) {
            $class = $definition->getClass();
            $owner = null === $class ? null : $this->ownerOf($class, $owners);

            if (null !== $owner && !isset($enabled[$owner])) {
                $builder->removeDefinition($id);
                $removed[$id] = true;
            }
        }

        foreach ($builder->getAliases() as $alias => $target) {
            if (isset($removed[(string) $target])) {
                $builder->removeAlias($alias);
            }
        }
    }

    /**
     * Two module classes in one namespace cannot tell their classes apart:
     * refuse it when one of them is listed.
     *
     * @param array<string, string> $owners module class => namespace prefix
     *
     * @throws LogicException naming the two modules and the namespace
     */
    private function refuseSharedNamespaces(array $owners): void
    {
        $listed = array_column($this->moduleLoader->getDefinitions(), 'class', 'class');
        $byNamespace = [];

        foreach ($owners as $module => $prefix) {
            $byNamespace[$prefix][] = $module;
        }

        foreach ($byNamespace as $prefix => $modules) {
            if (\count($modules) > 1 && array_intersect($modules, $listed) !== []) {
                sort($modules);

                throw new LogicException(sprintf('The modules "%s" share the namespace "%s"; give each module a namespace of its own.', implode('", "', $modules), rtrim($prefix, '\\')));
            }
        }
    }

    /**
     * @param array<string, string> $owners module class => namespace prefix
     */
    private function ownerOf(string $class, array $owners): ?string
    {
        $owner = null;
        $depth = -1;

        foreach ($owners as $module => $prefix) {
            if (str_starts_with($class, $prefix) && \strlen($prefix) > $depth) {
                $owner = $module;
                $depth = \strlen($prefix);
            }
        }

        return $owner;
    }

    /**
     * The namespace of a class with its trailing separator.
     */
    private function namespaceOf(string $class): string
    {
        $position = strrpos($class, '\\');

        return false === $position ? '' : substr($class, 0, $position + 1);
    }
}
