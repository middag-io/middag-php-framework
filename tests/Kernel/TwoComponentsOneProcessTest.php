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

use Closure;
use LogicException;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Inertia\InertiaAdapter;
use Middag\Framework\Http\Inertia\InertiaFactory;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Inertia\InertiaRequestListener;
use Middag\Framework\Http\Inertia\InertiaResponse;
use Middag\Framework\Http\Inertia\InertiaVersionManager;
use Middag\Framework\Http\Session\HostSessionStorage;
use Middag\Framework\Http\Session\SessionTarget;
use Middag\Framework\Kernel\ContainerFactory;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\HostContext;
use Middag\Framework\Kernel\Manager\HookManager;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Http\Inertia\Support\InertiaKernel;
use Middag\Framework\Tests\Http\Session\Fixture\ArrayHostSessionStorage;
use Middag\Framework\Tests\Http\Support\ContainerKernel;
use Middag\Framework\Tests\Kernel\Fixture\TwoComponents\Component;
use Middag\Framework\Tests\Kernel\Fixture\TwoComponents\ComponentAFacade;
use Middag\Framework\Tests\Kernel\Fixture\TwoComponents\ComponentAHookFacade;
use Middag\Framework\Tests\Kernel\Fixture\TwoComponents\ComponentBFacade;
use Middag\Framework\Tests\Kernel\Fixture\TwoComponents\ComponentBHookFacade;
use Middag\Framework\Tests\Persistence\Fixture\ComponentAModel;
use Middag\Framework\Tests\Persistence\Fixture\ComponentBModel;
use Middag\Ui\Envelope\Contract\ContractEnvelopeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RouteCollection;

/**
 * Two components, each with its own kernel, in one PHP process, interleaved:
 * A is inside handle() when B boots and runs a callback, then A continues.
 *
 * @internal
 */
#[CoversClass(InertiaRequestListener::class)]
#[CoversClass(ContainerFactory::class)]
final class TwoComponentsOneProcessTest extends TestCase
{
    /** @var list<Component> */
    private array $components = [];

    protected function setUp(): void
    {
        $this->clearInertia();
        // The default slot is process-wide: start from an empty one, so the
        // assertion that the two boots leave it untouched does not read what
        // an earlier test left there.
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
    }

    protected function tearDown(): void
    {
        foreach ($this->components as $component) {
            $component->shutdown();
        }

        $this->components = [];
        $this->clearInertia();
        HostContext::reset();
    }

    #[Test]
    public function anInterleavedBootLeavesBothContainersAlone(): void
    {
        $seenByB = [];
        $seenByA = [];
        $a = $this->bootA(['/page' => function () use (&$seenByA, &$seenByB): Response {
            $b = $this->bootB(['/hook' => static function () use (&$seenByB): Response {
                $seenByB = [
                    'hooks' => ComponentBHookFacade::getFacadeRoot(),
                    'dispatcher' => ComponentBModel::getEventDispatcher(),
                ];

                return new Response('b');
            }]);
            $b->kernel->handle(Request::create('/hook'), HttpKernelInterface::SUB_REQUEST);
            $seenByB['own'] = [$b->hooks(), $b->dispatcher(), $b->context()->componentName()];

            $seenByA = [
                'hooks' => ComponentAHookFacade::getFacadeRoot(),
                'dispatcher' => ComponentAModel::getEventDispatcher(),
            ];

            return new Response('a');
        }]);

        $a->kernel->handle(Request::create('/page'));

        [$bHooks, $bDispatcher, $bName] = $seenByB['own'];
        self::assertSame($bHooks, $seenByB['hooks']);
        self::assertSame($bDispatcher, $seenByB['dispatcher']);
        self::assertSame('b', $bName);
        self::assertSame($a->hooks(), $seenByA['hooks']);
        self::assertSame($a->dispatcher(), $seenByA['dispatcher']);
        self::assertNotSame($bHooks, $seenByA['hooks']);
        self::assertSame('a', $a->context()->componentName());
        self::assertNull(Model::getEventDispatcher(), 'the default Model slot stays untouched');
        self::assertNull(HostContext::get());
    }

    #[Test]
    public function aHookOfOneComponentDoesNotFireInTheOther(): void
    {
        $this->bootA();
        $this->bootB();
        $fired = [];

        ComponentBHookFacade::addAction('init', static function () use (&$fired): void {
            $fired[] = 'b';
        });

        ComponentAHookFacade::doAction('init');
        self::assertSame([], $fired);

        ComponentBHookFacade::doAction('init');
        self::assertSame(['b'], $fired);
    }

    #[Test]
    public function aFacadeSwapStaysInItsComponent(): void
    {
        $this->bootA();
        $b = $this->bootB();
        $fake = new HookManager();

        ComponentAHookFacade::swap($fake);

        self::assertSame($fake, ComponentAHookFacade::getFacadeRoot());
        self::assertSame($b->hooks(), ComponentBHookFacade::getFacadeRoot());
    }

    #[Test]
    public function terminateOfOneComponentKeepsTheOther(): void
    {
        $a = $this->bootA();
        $b = $this->bootB();
        $served = Request::create('/callback');
        $bResponse = $b->kernel->handle($served);
        ComponentBHookFacade::addAction('later', static fn (): null => null);

        // A ran as a guest inside B's request, then terminated.
        $guest = Request::create('/callback');
        $a->kernel->terminate($guest, $a->kernel->handle($guest, HttpKernelInterface::SUB_REQUEST));

        self::assertSame('user-of-b', $this->resolvedShared()['identity']);
        self::assertTrue(ComponentBHookFacade::hasAction('later'));

        $b->kernel->terminate($served, $bResponse);
        self::assertSame([], InertiaManager::getShared());
    }

    #[Test]
    public function hostContextStaysNullAfterTwoBoots(): void
    {
        $this->bootA();
        $this->bootB();

        self::assertNull(HostContext::get());
    }

    #[Test]
    public function twoComponentsNeverResolveAFacadeFromTheOtherContainer(): void
    {
        $a = $this->bootA();
        $b = $this->bootB();

        self::assertSame($a->hooks(), ComponentAHookFacade::getFacadeRoot());
        self::assertSame($b->hooks(), ComponentBHookFacade::getFacadeRoot());
        self::assertNotSame(ComponentAHookFacade::getFacadeRoot(), ComponentBHookFacade::getFacadeRoot());

        $default = new ReflectionMethod(AbstractFacade::class, 'slot');
        $state = $default->invoke(null, AbstractFacade::class);
        self::assertIsArray($state);
        self::assertNull($state['container'], 'the default facade slot stays untouched');
    }

    #[Test]
    public function aRequestStackBuiltByAnotherComponentKeepsTheCurrentRequest(): void
    {
        $current = [];
        $a = $this->bootA(['/page' => function () use (&$current): Response {
            $b = $this->bootB();
            $stack = $b->container()->get(HttpKernelFactory::REQUEST_STACK_ID);
            self::assertInstanceOf(RequestStack::class, $stack);
            $b->kernel->handle(Request::create('/callback'), HttpKernelInterface::SUB_REQUEST);
            $current[] = InertiaFactory::currentRequest()?->getPathInfo();

            return new Response('a');
        }]);

        $a->kernel->handle(Request::create('/page'));

        self::assertSame(['/page'], $current);
    }

    #[Test]
    public function aResetOfOneContainerKeepsTheOtherRequestStack(): void
    {
        $current = [];
        $a = $this->bootA(['/page' => static function () use (&$current): Response {
            $factory = new ContainerFactory(modelSlot: ComponentBModel::class);
            $container = $factory->build(new class implements BootstrapInterface {
                public function configure(ContainerBuilder $builder): void {}

                public function platform(): string
                {
                    return 'test';
                }

                public function getProjectRoot(): string
                {
                    return sys_get_temp_dir();
                }

                public function getOptions(): array
                {
                    return [];
                }
            });
            $container->get(HttpKernelFactory::REQUEST_STACK_ID);

            $factory->reset();
            $current[] = InertiaFactory::currentRequest()?->getPathInfo();

            return new Response('a');
        }]);

        $a->kernel->handle(Request::create('/page'));

        self::assertSame(['/page'], $current);
    }

    #[Test]
    public function aResetOfAGuestComponentKeepsTheSharedPropsOfTheServingOne(): void
    {
        // B serves a request of its own first, so its resetter is built
        // (Symfony resets only the services already built); then it forgets it.
        $b = $this->bootB();
        $b->kernel->handle(Request::create('/callback'));
        $b->resetServices();

        $shared = [];
        $a = $this->bootA(['/page' => function () use ($b, &$shared): Response {
            $b->kernel->handle(Request::create('/callback'), HttpKernelInterface::SUB_REQUEST);
            $b->resetServices();

            $shared = $this->resolvedShared();

            return new Response('a');
        }]);

        $a->kernel->handle(Request::create('/page'));

        self::assertSame('user-of-a', $shared['identity'] ?? null);
    }

    #[Test]
    public function aGuestComponentLeavesNoSharedPropAndNoInertiaSettingInThePageOfTheServingComponent(): void
    {
        $a = $this->bootA(['/page' => function (Request $request): InertiaResponse {
            $b = $this->bootB();
            $b->kernel->handle(Request::create('/callback'), HttpKernelInterface::SUB_REQUEST);
            ComponentBHookFacade::doAction('init');

            return InertiaFactory::render('Dashboard', [], $request);
        }]);

        $response = $a->kernel->handle(InertiaKernel::inertiaRequest('/page'));
        $page = json_decode((string) $response->getContent(), true);

        self::assertIsArray($page);
        self::assertSame(ContractEnvelopeInterface::VERSION . '.v-a', $page['version']);
        self::assertSame('user-of-a', $page['props']['identity']);
        self::assertSame('component-a', InertiaFactory::getAppId());
    }

    #[Test]
    public function theProviderOfOneComponentNeverReachesThePageOfTheOther(): void
    {
        $b = null;
        $a = $this->bootA(['/page' => function (Request $request) use (&$b): InertiaResponse {
            $b = $this->bootB(['/page' => static fn (Request $request): InertiaResponse => InertiaFactory::render('B', [], $request)]);
            $b->kernel->handle(Request::create('/callback'), HttpKernelInterface::SUB_REQUEST);

            return InertiaFactory::render('A', [], $request);
        }]);

        $request = InertiaKernel::inertiaRequest('/page');
        $response = $a->kernel->handle($request);
        $pageA = json_decode((string) $response->getContent(), true);
        $a->kernel->terminate($request, $response);

        self::assertIsArray($pageA);
        self::assertSame('a', $pageA['props']['only-a'] ?? null);
        self::assertArrayNotHasKey('only-b', $pageA['props']);

        // B then serves its own page in the same process.
        self::assertInstanceOf(Component::class, $b);
        $pageB = json_decode((string) $b->kernel->handle(InertiaKernel::inertiaRequest('/page'))->getContent(), true);

        self::assertIsArray($pageB);
        self::assertSame('b', $pageB['props']['only-b'] ?? null);
        self::assertSame('user-of-b', $pageB['props']['identity']);
        self::assertArrayNotHasKey('only-a', $pageB['props']);
    }

    #[Test]
    public function aGuestComponentThatRendersThroughTheAdapterGetsNoPropOfTheServingOne(): void
    {
        $thrown = null;
        $guestBody = null;
        $a = $this->bootA(['/page' => function () use (&$thrown, &$guestBody): Response {
            $b = $this->bootB(['/guest' => static fn (): mixed => InertiaAdapter::render('Guest')]);

            try {
                $guestBody = $b->kernel->handle(InertiaKernel::inertiaRequest('/guest'), HttpKernelInterface::SUB_REQUEST)->getContent();
            } catch (LogicException $logicException) {
                $thrown = $logicException;
            }

            return new Response('a');
        }]);

        $a->kernel->handle(InertiaKernel::inertiaRequest('/page'));

        self::assertNull($guestBody, "the guest page must not be built with the serving component's props");
        self::assertInstanceOf(LogicException::class, $thrown);
        self::assertStringContainsString('did not serve as its main request', $thrown->getMessage());
    }

    #[Test]
    public function aNestedHandleOfAnotherComponentWritesNoInertiaState(): void
    {
        $state = [];
        $a = $this->bootA(['/page' => function () use (&$state): Response {
            $b = $this->bootB();
            $b->kernel->handle(Request::create('/callback'), HttpKernelInterface::SUB_REQUEST);

            $state = $this->inertiaState();

            return new Response('a');
        }]);

        $a->kernel->handle(Request::create('/page'));

        self::assertSame(['version' => ContractEnvelopeInterface::VERSION . '.v-a', 'appId' => 'component-a', 'identity' => 'user-of-a', 'request' => '/page'], $state);
    }

    #[Test]
    public function aNestedHandleOfTheServingComponentWritesNoInertiaState(): void
    {
        $state = [];
        $recorded = null;
        $a = null;
        $a = $this->bootA(['/page' => function (Request $request) use (&$state, &$recorded, &$a): Response {
            \assert($a instanceof Component);
            $a->kernel->handle(Request::create('/callback'), HttpKernelInterface::SUB_REQUEST);
            $state = $this->inertiaState();
            $recorded = $a->kernel->listener()->isRecorded($request);

            return new Response('a');
        }]);

        $a->kernel->handle(Request::create('/page'));

        self::assertSame(['version' => ContractEnvelopeInterface::VERSION . '.v-a', 'appId' => 'component-a', 'identity' => 'user-of-a', 'request' => '/page'], $state);
        self::assertTrue($recorded);
    }

    #[Test]
    public function flashOfOneComponentIsNotConsumedByTheOther(): void
    {
        $storageA = new ArrayHostSessionStorage(save: true);
        $a = $this->hostSession('a', $storageA);
        $a->getFlashBag()->add('success', 'Saved by a.');
        $a->getFlashBag()->set('errors', ['name' => ['Required.']]);
        $a->set('_security.main.target_path', '/a/tickets');
        $a->save();

        $storageB = new ArrayHostSessionStorage(save: true);
        $storageB->setSessionData($storageA->store);

        $b = $this->hostSession('b', $storageB);

        self::assertSame([], $b->getFlashBag()->all(), 'b reads none of the flash messages or flashed errors of a');
        self::assertNull($b->get('_security.main.target_path'), 'b reads no intended URL of a');
        $b->save();

        $storageA2 = new ArrayHostSessionStorage(save: true);
        $storageA2->setSessionData($storageB->store);

        $again = $this->hostSession('a', $storageA2);

        self::assertSame(['Saved by a.'], $again->getFlashBag()->get('success'));
        self::assertSame(['name' => ['Required.']], $again->getFlashBag()->get('errors'));
        self::assertSame('/a/tickets', $again->get('_security.main.target_path'));
    }

    /**
     * @param array<string, Closure> $routes
     */
    private function bootA(array $routes = []): Component
    {
        return $this->components[] = Component::boot('a', ComponentAFacade::class, ComponentAHookFacade::class, ComponentAModel::class, $routes);
    }

    /**
     * @param array<string, Closure> $routes
     */
    private function bootB(array $routes = []): Component
    {
        return $this->components[] = Component::boot('b', ComponentBFacade::class, ComponentBHookFacade::class, ComponentBModel::class, $routes);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolvedShared(): array
    {
        return array_map(static fn (mixed $value): mixed => $value instanceof Closure ? $value() : $value, InertiaManager::getShared());
    }

    /**
     * @return array{version: string, appId: string, identity: mixed, request: null|string}
     */
    private function inertiaState(): array
    {
        return [
            'version' => InertiaVersionManager::getVersion(),
            'appId' => InertiaFactory::getAppId(),
            'identity' => $this->resolvedShared()['identity'] ?? null,
            'request' => InertiaFactory::currentRequest()?->getPathInfo(),
        ];
    }

    private function hostSession(string $component, ArrayHostSessionStorage $storage): Session
    {
        $kernel = ContainerKernel::build(
            new RouteCollection(),
            configure: static function (ContainerBuilder $container) use ($component, $storage): void {
                $container->set('test.host_storage', $storage);
                $container->register('test.host_storage')->setSynthetic(true)->setPublic(true);
                $container->setAlias(HostSessionStorage::class, 'test.host_storage')->setPublic(true);
                HttpKernelFactory::registerSession($container, SessionTarget::Host, [
                    'attributes_key' => '_middag_' . $component . '_attributes',
                    'flash_key' => '_middag_' . $component . '_flashes',
                ]);
            },
        );
        $kernel->container->set('test.host_storage', $storage);

        $session = $kernel->container->get(HttpKernelFactory::SESSION_ID);
        self::assertInstanceOf(Session::class, $session);

        return $session;
    }

    private function clearInertia(): void
    {
        InertiaAdapter::reset();
        InertiaFactory::reset();
        InertiaVersionManager::reset();
        InertiaManager::flush();
    }
}
