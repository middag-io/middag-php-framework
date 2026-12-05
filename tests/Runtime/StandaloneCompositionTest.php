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
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Http\EventListener\CorsListener;
use Middag\Framework\Http\EventListener\RateLimitListener;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\EventListener\RouteMiddlewareListener;
use Middag\Framework\Http\EventListener\SecurityHeadersListener;
use Middag\Framework\Http\Inertia\XsrfCookieListener;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\CsrfTokenShareListener;
use Middag\Framework\Http\Session\FlashShareListener;
use Middag\Framework\Http\Session\RequestSessionListener;
use Middag\Framework\Http\Session\SaveSessionListener;
use Middag\Framework\Http\Session\SessionCacheControlListener;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\EventListener\HttpResetServicesListener;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixtures\App\Module\ReportsModule;
use Middag\Framework\Tests\Fixtures\App\Support\GuestAuthenticator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\EventListener\ValidateRequestListener;
use Symfony\Component\HttpKernel\KernelEvents;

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

    /** The parameter list of create(), name => required. */
    private const array OPTIONS = [
        'projectDir' => true,
        'debug' => true,
        'authenticator' => true,
        'accessDefault' => true,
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
    ];

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove([self::APP . '/var', self::GUARDED . '/var']);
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
                self::assertContains($parameter->getName(), ['trustedProxies', 'trustedHosts', 'modules', 'transports'], 'only the documented lists are arrays');
            }
        }

        self::assertSame(self::OPTIONS, $actual);
    }

    #[Test]
    public function debugIsRequired(): void
    {
        $this->expectException(ArgumentCountError::class);

        // @phpstan-ignore arguments.count (the missing argument is the point)
        StandaloneApp::create(projectDir: self::APP, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public);
    }

    #[Test]
    public function anUnknownOptionCannotBePassed(): void
    {
        $this->expectException(Error::class);
        $this->expectExceptionMessage('Unknown named parameter $csrf');

        // @phpstan-ignore argument.unknown (the unknown option is the point)
        StandaloneApp::create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, csrf: false);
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
        } catch (LogicException $refused) {
            self::assertStringContainsString('AccountController', $refused->getMessage());
            self::assertStringContainsString('#[Auth]', $refused->getMessage());
        }
    }

    #[Test]
    public function noneIsTheOnlyWayToRunWithoutAnAuthenticator(): void
    {
        $authenticator = (new ReflectionMethod(StandaloneApp::class, 'create'))->getParameters()[2]->getType();

        self::assertSame('Middag\Framework\Http\Contract\AuthenticatorInterface|Middag\Framework\Runtime\NoAuthenticator', (string) $authenticator);
        self::assertFalse($authenticator?->allowsNull());
        self::assertSame(['None'], array_map(static fn (NoAuthenticator $case): string => $case->name, NoAuthenticator::cases()));
    }

    #[Test]
    public function csrfFollowsOneCondition(): void
    {
        self::assertTrue(StandaloneApp::csrfEnabled(true));
        self::assertTrue(StandaloneApp::csrfEnabled(false));

        foreach ([new GuestAuthenticator(), NoAuthenticator::None] as $authenticator) {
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
    public function aModuleRouteAnswersAndItsExtensionAndPassAreApplied(): void
    {
        $app = $this->create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test', modules: [ReportsModule::class]);

        $response = $app->handle(Request::create('http://localhost/reports'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Reports (compiled)', $response->getContent(), 'the extension set the title and the pass compiled the heading');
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
        } catch (InvalidArgumentException $refused) {
            self::assertStringContainsString('"trustedHosts"', $refused->getMessage());
        }

        $this->create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test', trustedProxies: ['10.0.0.1']);

        $this->expectException(LogicException::class);
        $this->create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test', trustedProxies: ['10.0.0.2']);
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
