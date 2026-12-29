<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use ArgumentCountError;
use Error;
use FilesystemIterator;
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Bus\NullUserContextResolver;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Cache\Internal\GuardedPool;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Filesystem\LocalFilesystem;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Renderer\RendererRegistry;
use Middag\Framework\Http\Attribute\Cors;
use Middag\Framework\Http\Client\RequestIdHttpClient;
use Middag\Framework\Http\EventListener\CorsListener;
use Middag\Framework\Http\EventListener\RateLimitListener;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\EventListener\RouteMiddlewareListener;
use Middag\Framework\Http\EventListener\SecurityHeadersListener;
use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Inertia\XsrfCookieListener;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\CsrfTokenShareListener;
use Middag\Framework\Http\Session\FlashShareListener;
use Middag\Framework\Http\Session\RequestSessionListener;
use Middag\Framework\Http\Session\SaveSessionListener;
use Middag\Framework\Http\Session\SessionCacheControlListener;
use Middag\Framework\Kernel\Bootstrap\EnvConfigResolver;
use Middag\Framework\Kernel\Bootstrap\NullMaintenanceGate;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\Framework\Kernel\Contract\MaintenanceGateInterface;
use Middag\Framework\Kernel\EventListener\HttpResetServicesListener;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Logging\Contract\ActorResolverInterface;
use Middag\Framework\Logging\Contract\OriginResolverInterface;
use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\NullActorResolver;
use Middag\Framework\Logging\NullOriginResolver;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Mail\Transport\ApplicationTransport;
use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use Middag\Framework\Observability\NullErrorReporter;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\SecurityHeaders;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Security\Contract\SignatureVerifierInterface;
use Middag\Framework\Security\HmacSignatureVerifier;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixtures\App\Support\GuestAuthenticator;
use Middag\Framework\Translation\TellingTranslator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use SplFileInfo;
use Symfony\Component\Cache\Adapter\AdapterInterface as CacheAdapterInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\EventListener\ValidateRequestListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The standalone composition (FW-025): closed options, the access pairs, one
 * CSRF condition and the fixed listener order.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
final class StandaloneCompositionTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/App';

    private const string GUARDED = __DIR__ . '/../Fixtures/GuardedApp';

    private const string COMPOSED = __DIR__ . '/../Fixtures/ComposedApp';

    /** The parameter list of create(), name => required. */
    private const array OPTIONS = [
        'projectDir' => true,
        'authenticator' => true,
        'debug' => false,
        'accessDefault' => false,
        'environment' => false,
        'cookie' => false,
        'flashBag' => false,
        'trustedProxies' => false,
        'trustedHeaders' => false,
        'trustedHosts' => false,
        'renderer' => false,
        'logger' => false,
        'modules' => false,
        'transports' => false,
        'failureTransport' => false,
        'databaseUrl' => false,
        'mailerDsn' => false,
        'cors' => false,
        'rateLimit' => false,
        'securityHeaders' => false,
        'inertia' => false,
        'storageDirectory' => false,
        'delivery' => false,
        'scheduleTimezone' => false,
        'schedule' => false,
        'sessionLifetime' => false,
        'version' => false,
        'failurePolicy' => false,
        'maintenance' => false,
        'maintenanceCapability' => false,
        'mailSafeAddress' => false,
    ];

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove([self::APP . '/var', self::GUARDED . '/var', self::COMPOSED . '/var']);
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        Environment::reset();
        $this->releaseSlots();
    }

    #[Test]
    public function options(): void
    {
        $class = new ReflectionClass(StandaloneApp::class);
        $create = new ReflectionMethod(StandaloneApp::class, 'create');

        self::assertTrue($class->isFinal());
        self::assertTrue($class->getConstructor()?->isPrivate());
        self::assertStringContainsString('@api', (string) $class->getDocComment());
        self::assertStringNotContainsString('@experimental', (string) $class->getDocComment());

        $actual = [];

        foreach ($create->getParameters() as $parameter) {
            $actual[$parameter->getName()] = !$parameter->isOptional();
            self::assertFalse($parameter->isVariadic(), 'no variadic catch-all');
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && 'array' === $type->getName()) {
                self::assertContains($parameter->getName(), ['trustedProxies', 'trustedHosts', 'modules', 'transports', 'delivery'], 'only the documented lists are arrays');
            }
        }

        self::assertSame(self::OPTIONS, $actual);
    }

    #[Test]
    public function whoSaysNothingHidesTheDetailsAndClosesTheRoutes(): void
    {
        $app = $this->create(projectDir: self::APP, authenticator: new GuestAuthenticator(), environment: 'test', trustedHosts: ['^localhost$']);
        $container = $app->container();
        self::assertInstanceOf(Container::class, $container);

        self::assertFalse($container->getParameter('kernel.debug'));
        self::assertSame(401, $app->handle(Request::create('https://localhost/dashboard', server: ['HTTP_ACCEPT' => 'application/json']))->getStatusCode());
    }

    #[Test]
    public function theAuthenticatorIsRequired(): void
    {
        $this->expectException(ArgumentCountError::class);

        // @phpstan-ignore arguments.count (the missing argument is the point)
        StandaloneApp::create(projectDir: self::APP);
    }

    #[Test]
    public function anUnknownOptionCannotBePassed(): void
    {
        $this->expectException(Error::class);
        $this->expectExceptionMessage('Unknown named parameter $csrf');

        // @phpstan-ignore argument.unknown (the unknown option is the point)
        StandaloneApp::create(projectDir: self::APP, authenticator: NoAuthenticator::None, debug: true, accessDefault: AccessDefault::Public, csrf: false);
    }

    #[Test]
    public function access(): void
    {
        foreach ([
            [NoAuthenticator::None, AccessDefault::RequireLogin, 'NoAuthenticator::None'],
            [new GuestAuthenticator(), AccessDefault::Public, 'Public but an "authenticator"'],
        ] as [$authenticator, $default, $message]) {
            try {
                $this->create(projectDir: self::APP, debug: true, authenticator: $authenticator, accessDefault: $default, environment: 'test');
                self::fail('the pair is refused');
            } catch (InvalidArgumentException $refused) {
                self::assertStringContainsString($message, $refused->getMessage());
                self::assertStringContainsString('"accessDefault"', $refused->getMessage());
            }
        }

        try {
            $this->create(projectDir: realpath(self::GUARDED) ?: self::GUARDED, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test');
            self::fail('an #[Auth] route without an authenticator does not boot');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('AccountController', $logicException->getMessage());
            self::assertStringContainsString('#[Auth]', $logicException->getMessage());
        }
    }

    #[Test]
    public function noneIsTheOnlyWayToRunWithoutAnAuthenticator(): void
    {
        $authenticator = (new ReflectionMethod(StandaloneApp::class, 'create'))->getParameters()[1]->getType();

        self::assertSame('Middag\Framework\Http\Contract\AuthenticatorInterface|Middag\Framework\Runtime\NoAuthenticator|string', (string) $authenticator, 'an instance, a class-string or None; never an array');
        self::assertFalse($authenticator?->allowsNull());
        self::assertSame(['None'], array_map(static fn (NoAuthenticator $case): string => $case->name, NoAuthenticator::cases()));
    }

    #[Test]
    public function csrfFollowsOneCondition(): void
    {
        self::assertTrue(StandaloneApp::csrfEnabled(true));
        self::assertTrue(StandaloneApp::csrfEnabled(false));

        foreach ([new GuestAuthenticator(), NoAuthenticator::None] as $authenticator) {
            $container = $this->app($authenticator)->container();
            self::assertInstanceOf(Container::class, $container);
            self::assertTrue($container->getParameter(StandaloneBootstrap::CSRF_ENABLED_PARAMETER), 'the guarantees pass reads the same condition');

            $classes = array_keys($this->priorities($this->app($authenticator), KernelEvents::CONTROLLER));
            self::assertContains(CsrfTokenShareListener::class, $classes);
            self::assertContains(XsrfCookieListener::class, array_keys($this->priorities($this->app($authenticator), KernelEvents::RESPONSE)));
        }
    }

    #[Test]
    public function listenerOrder(): void
    {
        $app = $this->app(new GuestAuthenticator());

        self::assertSame([
            ValidateRequestListener::class => 256,
            RateLimitListener::class => 252,
            CorsListener::class => 250,
            RequestSessionListener::class => 128,
            FlashShareListener::class => 120,
            RouterListener::class => 32,
        ], $this->only($this->priorities($app, KernelEvents::REQUEST), [ValidateRequestListener::class, RateLimitListener::class, CorsListener::class, RequestSessionListener::class, FlashShareListener::class, RouterListener::class]));

        self::assertSame([
            RouteAccessListener::class => 128,
            CsrfTokenShareListener::class => 118,
            RouteMiddlewareListener::class => 64,
        ], $this->only($this->priorities($app, KernelEvents::CONTROLLER), [RouteAccessListener::class, CsrfTokenShareListener::class, RouteMiddlewareListener::class]));

        self::assertSame([
            XsrfCookieListener::class => -100,
            SecurityHeadersListener::class => -200,
            SessionCacheControlListener::class => -1000,
            SaveSessionListener::class => -1001,
        ], $this->only($this->priorities($app, KernelEvents::RESPONSE), [XsrfCookieListener::class, SecurityHeadersListener::class, SessionCacheControlListener::class, SaveSessionListener::class]));

        self::assertSame([HttpResetServicesListener::class => -1024], $this->only($this->priorities($app, KernelEvents::TERMINATE), [HttpResetServicesListener::class]));
    }

    #[Test]
    public function aNullRateLimitTurnsTheListenerOff(): void
    {
        $app = $this->create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test', rateLimit: null);

        self::assertNotContains(RateLimitListener::class, array_keys($this->priorities($app, KernelEvents::REQUEST)));
    }

    #[Test]
    public function trustedNetworkRules(): void
    {
        foreach (['*', 'REMOTE_ADDR', '0.0.0.0/0', '::/0'] as $proxy) {
            try {
                $this->create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test', trustedProxies: [$proxy]);
                self::fail(sprintf('"%s" is refused', $proxy));
            } catch (InvalidArgumentException $refused) {
                self::assertStringContainsString('"trustedProxies"', $refused->getMessage());
            }
        }

        try {
            $this->create(projectDir: self::APP, debug: false, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test');
            self::fail('hosts are required without debug');
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::assertStringContainsString('"trustedHosts"', $invalidArgumentException->getMessage());
        }

        $this->create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test', trustedProxies: ['10.0.0.1']);

        $this->expectException(LogicException::class);
        $this->create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test', trustedProxies: ['10.0.0.2']);
    }

    #[Test]
    public function theGlobalCorsOptionAddsHeadersEndToEndAndNeverAnswersAPreflight(): void
    {
        $app = $this->create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test', cors: new Cors(origins: ['https://front.example.test'], credentials: true));

        $listed = $app->handle(Request::create('http://localhost/', server: ['HTTP_ORIGIN' => 'https://front.example.test']));
        self::assertSame(200, $listed->getStatusCode());
        self::assertSame('https://front.example.test', $listed->headers->get('Access-Control-Allow-Origin'));
        self::assertSame('true', $listed->headers->get('Access-Control-Allow-Credentials'));

        $error = $app->handle(Request::create('http://localhost/boom', server: ['HTTP_ORIGIN' => 'https://front.example.test', 'HTTP_ACCEPT' => 'application/json']));
        self::assertSame(500, $error->getStatusCode());
        self::assertSame('https://front.example.test', $error->headers->get('Access-Control-Allow-Origin'), 'an error response carries the headers too');

        $other = $app->handle(Request::create('http://localhost/', server: ['HTTP_ORIGIN' => 'https://evil.example.test']));
        self::assertNull($other->headers->get('Access-Control-Allow-Origin'), 'an origin off the list is not reflected');

        $preflight = $app->handle(Request::create('http://localhost/', 'OPTIONS', server: ['HTTP_ORIGIN' => 'https://front.example.test', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET']));
        self::assertNotSame(204, $preflight->getStatusCode(), 'the global option never answers a preflight');
    }

    #[Test]
    public function theCompositionSendsNoHstsWithDebug(): void
    {
        $debug = $this->create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test');
        self::assertFalse($debug->handle(Request::create('https://localhost/'))->headers->has('Strict-Transport-Security'));

        $this->tearDown();
        $production = $this->create(projectDir: self::APP, debug: false, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test', trustedHosts: ['^localhost$']);
        self::assertTrue($production->handle(Request::create('https://localhost/'))->headers->has('Strict-Transport-Security'));
    }

    #[Test]
    public function dumpHoldsNoObjectAndNoDsn(): void
    {
        $databaseUrl = 'mysql://app:db-secret-7f3a@db.example.test:3306/app';
        $mailerDsn = 'smtp://mailer:mail-secret-9c2e@mail.example.test:25';
        $cacheRoot = self::APP . '/var/cache/test/container';
        (new Filesystem())->remove(self::APP . '/var');

        $app = $this->create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test', databaseUrl: $databaseUrl, mailerDsn: $mailerDsn);

        $container = $app->container();
        self::assertInstanceOf(Container::class, $container);
        $parameters = $container->getParameterBag()->all();
        array_walk_recursive($parameters, static function (mixed $value, int|string $name): void {
            self::assertTrue(null === $value || \is_scalar($value), sprintf('the parameter "%s" is a scalar', $name));
        });

        $dumped = glob($cacheRoot . '/*/*') ?: [];
        self::assertNotSame([], $dumped, 'the container was dumped');
        $keys = array_map(static fn (string $directory): string => basename($directory), glob($cacheRoot . '/*', \GLOB_ONLYDIR) ?: []);
        self::assertCount(1, $keys);

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cacheRoot, FilesystemIterator::SKIP_DOTS)) as $file) {
            \assert($file instanceof SplFileInfo);
            $contents = (string) file_get_contents($file->getPathname());

            foreach (['db-secret-7f3a', 'mail-secret-9c2e', 'db.example.test', 'mail.example.test'] as $secret) {
                self::assertStringNotContainsString($secret, $contents, sprintf('%s holds no DSN part', $file->getFilename()));
            }
        }

        $this->tearDown();
        $this->create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test', databaseUrl: $databaseUrl, mailerDsn: $mailerDsn, securityHeaders: new SecurityHeaders(hstsMaxAge: 60));

        $changed = array_map(static fn (string $directory): string => basename($directory), glob($cacheRoot . '/*', \GLOB_ONLYDIR) ?: []);
        self::assertCount(2, $changed, 'a changed field of a value object changes the cache key');
    }

    #[Test]
    public function portDefaults(): void
    {
        $app = $this->create(projectDir: self::COMPOSED, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test');
        $response = $app->handle(Request::create('/port-defaults'));

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([
            UserContextResolverInterface::class => NullUserContextResolver::class,
            FilesystemInterface::class => LocalFilesystem::class,
            ConfigResolverInterface::class => EnvConfigResolver::class,
            MaintenanceGateInterface::class => NullMaintenanceGate::class,
            CacheAdapterInterface::class => GuardedPool::class,
            TransportInterface::class => ApplicationTransport::class,
            HttpClientInterface::class => RequestIdHttpClient::class,
            TranslatorInterface::class => TellingTranslator::class,
            RecurringCommandCatalog::class => RecurringCommandCatalog::class,
            ActorResolverInterface::class => NullActorResolver::class,
            OriginResolverInterface::class => NullOriginResolver::class,
            SecretRedactorInterface::class => DefaultSecretRedactor::class,
            ErrorReporterInterface::class => NullErrorReporter::class,
            SignatureVerifierInterface::class => HmacSignatureVerifier::class,
            PasswordHasherInterface::class => NativePasswordHasher::class,
        ], json_decode((string) $response->getContent(), true));
    }

    #[Test]
    public function terminateResetsRequestState(): void
    {
        $app = $this->create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test', inertia: new InertiaConfiguration());
        $request = Request::create('/');
        $response = $app->handle($request);
        InertiaManager::share('leak', 'first request');

        $app->terminate($request, $response);

        self::assertArrayNotHasKey('leak', InertiaManager::getShared());
    }

    #[Test]
    public function sessionStorageByEnvironment(): void
    {
        $test = $this->create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test');
        self::assertSame(200, $test->handle(Request::create('/session'))->getStatusCode(), 'the mock storage serves the test environment');

        $this->tearDown();
        $dev = $this->create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'dev');
        $response = $dev->handle(Request::create('/session', server: ['HTTP_ACCEPT' => 'application/json']));

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('does not run on the CLI SAPI', (string) $response->getContent());
    }

    #[Test]
    public function hostEntriesOnly(): void
    {
        $container = $this->app(NoAuthenticator::None)->container();

        self::assertTrue($container->has(LoggerInterface::class), 'a host entry is public');
        self::assertTrue($container->has(EventDispatcherRegistrar::SERVICE_ID), 'a host entry is public');
        self::assertFalse($container->has(RendererRegistry::class), 'a framework service stays private');
        self::assertFalse($container->has(FormValidator::class), 'a framework service stays private');
    }

    /**
     * A composition after the facade and Model slots of the previous one are
     * released, as a new process would start.
     */
    private function create(mixed ...$options): StandaloneApp
    {
        $this->releaseSlots();

        // @phpstan-ignore argument.type (the named options are forwarded as they are)
        return StandaloneApp::create(...$options);
    }

    private function releaseSlots(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }

    private function app(object $authenticator): StandaloneApp
    {
        $none = $authenticator instanceof NoAuthenticator;

        return $this->create(
            projectDir: self::APP,
            debug: true,
            authenticator: $none ? NoAuthenticator::None : $authenticator,
            accessDefault: $none ? AccessDefault::Public : AccessDefault::RequireLogin,
            environment: 'test',
        );
    }

    /**
     * @return array<class-string, int> listener class => priority, in dispatch order
     */
    private function priorities(StandaloneApp $app, string $event): array
    {
        $dispatcher = $app->container()->get(EventDispatcherRegistrar::SERVICE_ID);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $priorities = [];

        foreach ($dispatcher->getListeners($event) as $listener) {
            if (\is_array($listener) && \is_object($listener[0])) {
                $priorities[$listener[0]::class] ??= (int) $dispatcher->getListenerPriority($event, $listener);
            }
        }

        return $priorities;
    }

    /**
     * @param array<class-string, int> $priorities
     * @param list<class-string>       $classes
     *
     * @return array<class-string, int>
     */
    private function only(array $priorities, array $classes): array
    {
        return array_intersect_key($priorities, array_flip($classes));
    }
}
