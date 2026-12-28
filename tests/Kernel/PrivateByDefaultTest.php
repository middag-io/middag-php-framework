<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel;

use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\ResponseEmitterInterface;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Session\SessionTarget;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\ContainerFactory;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\Framework\Kernel\Manager\HookManager;
use Middag\Framework\Kernel\ServiceDiscovery;
use Middag\Framework\Logging\LoggerFactory;
use Middag\Framework\Observability\ErrorReports;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Privacy\PersonalData;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixture\PrivateDefaults\src\AnonymousAuthenticator;
use Middag\Framework\Tests\Fixture\PrivateDefaults\src\ComponentFacade;
use Middag\Framework\Tests\Fixture\PrivateDefaults\src\Greeting;
use Middag\Framework\Tests\Fixture\PrivateDefaults\src\GreetingInterface;
use Middag\Framework\Tests\Fixture\PrivateDefaults\src\PingHandler;
use Middag\Framework\Tests\Fixture\PrivateDefaults\src\ProbeController;
use Middag\Framework\Tests\Fixture\PrivateDefaults\src\ProbeHooks;
use Middag\Framework\Tests\Fixture\PrivateDefaults\src\ProbeModule;
use Middag\Framework\Tests\Fixture\PrivateDefaults\src\StampMiddleware;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The standalone composition with every discovered service and framework
 * default private: what the framework reads still works, through injection,
 * locators and the host visibility pass, and nothing else is reachable by id
 * from outside the container.
 *
 * Each test checks behaviour, not only `has()`.
 *
 * @internal
 */
#[CoversClass(ContainerFactory::class)]
#[CoversClass(ServiceDiscovery::class)]
#[CoversClass(HostVisibilityPass::class)]
final class PrivateByDefaultTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../Fixture/PrivateDefaults';

    private const string NAMESPACE = 'Middag\Framework\Tests\Fixture\PrivateDefaults\src';

    /**
     * Every public id of the dumped standalone container, sorted: the host
     * entries, the listed ids, the facade accessors, the controller and the
     * container itself. Any other public id is a regression.
     *
     * @var list<string>
     */
    private const array PUBLIC_IDS = [
        RecurringCommandCatalog::class,
        ResponseEmitterInterface::class,
        HookManagerInterface::class,
        LoggerFactory::class,
        ErrorReports::class,
        PersonalData::class,
        GreetingInterface::class,
        ProbeController::class,
        RequestStack::class,
        HttpKernelInterface::class,
        'event_dispatcher',
        'http_kernel',
        'messenger.bus.default',
        'middag.command.log_debug',
        'middag.command.routes_access',
        'middag.command.translations_compare',
        'middag.event_dispatcher.limited',
        'middag.facade_swaps',
        'middag.hook_register_locator',
        'middag.log.acting_user',
        'middag.log.debug_pool',
        'middag.session',
        'middag.worker_factory',
        'request_stack',
        'service_container',
        'validator',
    ];

    private ContainerFactory $factory;

    private string $cacheDirectory;

    /** @var array<string, false|string> the process environment variables saved in setUp() */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        // The public ids depend on the environment (the test-services locator
        // exists only in test): pin the default one, whatever an earlier test
        // reported as the host hint or left in the process environment.
        foreach (['MIDDAG_ENV', 'APP_ENV'] as $name) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name);
        }

        Environment::reset();
        PingHandler::$handled = [];
        ProbeHooks::$calls = 0;
        $this->cacheDirectory = sys_get_temp_dir() . '/middag-private-defaults-' . bin2hex(random_bytes(4));
        // The production shape: the dumped container, where `has()` answers
        // for public ids only.
        $this->factory = new ContainerFactory(cacheDirectory: $this->cacheDirectory);
    }

    protected function tearDown(): void
    {
        // build() binds the default Model slot; leave it empty for the next test.
        Model::unsetEventDispatcher();
        $this->factory->reset();
        AbstractFacade::clearResolvedInstances();
        (new Filesystem())->remove($this->cacheDirectory);
        Environment::reset();

        foreach ($this->savedEnv as $name => $value) {
            putenv(false === $value ? $name : $name . '=' . $value);
        }
    }

    #[Test]
    public function aHandlerWithoutInjectionIsStillFoundByTheBus(): void
    {
        $response = $this->send($this->container(), '/ping');

        self::assertSame('sent', $response->getContent());
        self::assertSame(['hello'], PingHandler::$handled);
    }

    #[Test]
    public function aRouteMiddlewareIsStillResolved(): void
    {
        $response = $this->send($this->container(), '/open');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('stamped', $response->headers->get('X-Stamp'));
    }

    #[Test]
    public function theAuthenticatorStaysAndAProtectedRouteAnswers401(): void
    {
        $container = $this->container();

        self::assertFalse($container->has(AuthenticatorInterface::class), 'the authenticator is private');
        self::assertFalse($container->has(AnonymousAuthenticator::class));
        self::assertSame(401, $this->send($container, '/guarded')->getStatusCode(), 'the access gate still has it');
    }

    #[Test]
    public function aModuleHookStillFires(): void
    {
        $container = $this->container();

        self::assertFalse($container->has(ProbeHooks::class), 'the hook register is private');

        $module = new ProbeModule();
        $module->register($container);

        $this->factory->bootModules([$module]);

        self::assertSame(1, ProbeHooks::$calls);
    }

    #[Test]
    public function aDiscoveredServiceIsNotReachableFromOutside(): void
    {
        $container = $this->container();

        foreach ([Greeting::class, PingHandler::class, StampMiddleware::class, ProbeHooks::class] as $id) {
            self::assertFalse($container->has($id), $id);
        }

        // ...and it still works where it is injected.
        self::assertSame('real', $this->send($container, '/greet')->getContent());
    }

    #[Test]
    public function theHookFacadeAndAComponentFacadeWorkInTheStandaloneComposition(): void
    {
        $this->container();
        $calls = [];

        HookFacade::addAction('private.defaults', static function (string $value) use (&$calls): void {
            $calls[] = $value;
        });
        HookFacade::doAction('private.defaults', 'fired');

        self::assertTrue(HookFacade::hasAction('private.defaults'));
        self::assertSame(['fired'], $calls);
        self::assertSame('real', ComponentFacade::greet());
    }

    #[Test]
    public function aSwapStillHoldsForTheFacadeTheIdAndTheActionArgument(): void
    {
        $container = $this->container();
        $fake = new class implements GreetingInterface {
            public function greet(): string
            {
                return 'fake';
            }
        };

        ComponentFacade::swap($fake);

        self::assertSame('fake', ComponentFacade::greet(), 'facade');
        self::assertSame($fake, $container->get(GreetingInterface::class), 'access by the accessor id');
        self::assertSame('fake', $this->send($container, '/greet')->getContent(), 'action argument');
    }

    #[Test]
    public function theControllerContainerSeesOnlyItsSubscribedIds(): void
    {
        $response = $this->send($this->container(), '/probe');

        self::assertSame(
            ['requestStack' => true, 'greeting' => false, 'concrete' => false],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function theOnlyPublicDiscoveredIdsAreTheControllerAndTheFacadeAccessor(): void
    {
        $container = $this->container();
        self::assertInstanceOf(Container::class, $container);

        $discovered = array_values(array_filter(
            $container->getServiceIds(),
            static fn (string $id): bool => str_starts_with($id, self::NAMESPACE),
        ));
        sort($discovered);

        self::assertSame([GreetingInterface::class, ProbeController::class], $discovered);
    }

    #[Test]
    public function theDumpedStandaloneContainerListsExactlyTheExpectedPublicIds(): void
    {
        $container = $this->container();
        self::assertInstanceOf(Container::class, $container);

        $public = array_values(array_filter(
            $container->getServiceIds(),
            static fn (string $id): bool => !str_starts_with($id, '.'),
        ));
        sort($public);

        self::assertSame(self::PUBLIC_IDS, $public, 'a framework default or a discovered service became public');
    }

    #[Test]
    public function theInMemoryContainerRefusesAPrivateIdToo(): void
    {
        $container = (new ContainerFactory())->build($this->bootstrap(), [], self::ROOT, self::NAMESPACE);

        $this->expectException(ServiceNotFoundException::class);
        $container->get(Greeting::class);
    }

    public static function routes(): RouteCollection
    {
        $routes = new RouteCollection();

        foreach (['open', 'guarded', 'ping', 'greet', 'probe'] as $action) {
            $defaults = ['_controller' => ProbeController::class . '::' . $action];

            if ($action === 'open') {
                $defaults['_middleware'] = [StampMiddleware::class];
            }

            $routes->add($action, (new Route('/' . $action, $defaults))->setMethods(['GET']));
        }

        return $routes;
    }

    private function container(): ContainerInterface
    {
        return $this->factory->build($this->bootstrap(), [], self::ROOT, self::NAMESPACE);
    }

    private function send(ContainerInterface $container, string $path): Response
    {
        $kernel = $container->get(HttpKernelInterface::class);
        self::assertInstanceOf(HttpKernelInterface::class, $kernel);

        $request = Request::create($path, 'GET', server: ['HTTP_ACCEPT' => 'application/json']);
        $response = $kernel->handle($request);

        if (method_exists($kernel, 'terminate')) {
            $kernel->terminate($request, $response);
        }

        return $response;
    }

    private function bootstrap(): BootstrapInterface
    {
        return new class implements BootstrapInterface {
            public function configure(ContainerBuilder $builder): void
            {
                $builder->setParameter('kernel.debug', false);
                $builder->register(RouteCollection::class, RouteCollection::class)
                    ->setFactory([PrivateByDefaultTest::class, 'routes']);
                $builder->register(RequestContext::class, RequestContext::class);
                $builder->register(HookManagerInterface::class, HookManager::class);
                $builder->setAlias(AuthenticatorInterface::class, AnonymousAuthenticator::class);
                HttpKernelFactory::registerSession($builder, SessionTarget::Standalone, ['mock_storage' => true]);
            }

            public function platform(): string
            {
                return 'standalone';
            }

            public function getProjectRoot(): string
            {
                return '';
            }

            /** @return array<string, mixed> */
            public function getOptions(): array
            {
                return [];
            }
        };
    }
}
