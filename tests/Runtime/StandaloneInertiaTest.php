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

use Middag\Framework\Http\EventListener\RateLimitListener;
use Middag\Framework\Http\Inertia\InertiaAdapter;
use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\Framework\Http\Inertia\InertiaFactory;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Inertia\InertiaRequestListener;
use Middag\Framework\Http\Inertia\InertiaVersionManager;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\RateLimitPolicy;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixtures\App\src\CountingSharedProps;
use Middag\Ui\Envelope\Contract\ContractEnvelopeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The `inertia` option of the standalone composition.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
#[CoversClass(InertiaRequestListener::class)]
#[CoversClass(StandaloneBootstrap::class)]
final class StandaloneInertiaTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/App';

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function tearDown(): void
    {
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
        InertiaAdapter::reset();
        InertiaFactory::reset();
        InertiaVersionManager::reset();
        InertiaManager::flush();
    }

    #[Test]
    public function theStandaloneListenerWritesTheConfiguredInertiaSettings(): void
    {
        $app = $this->app(new InertiaConfiguration(version: 'v42', appId: 'shop'));

        $response = $app->handle(Request::create('/page', server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => ContractEnvelopeInterface::VERSION . '.v42']));

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(ContractEnvelopeInterface::VERSION . '.v42', InertiaVersionManager::getVersion());
        self::assertSame('shop', InertiaFactory::getAppId());
        self::assertSame('Page', json_decode((string) $response->getContent(), true)['component'] ?? null);
    }

    #[Test]
    public function withoutTheOptionAnInertiaResponseThrows(): void
    {
        $app = $this->app(null);

        self::assertNotContains(InertiaRequestListener::class, $this->listenerClasses($app));

        $response = $app->handle(Request::create('/page', server: ['HTTP_X_INERTIA' => 'true', 'HTTP_ACCEPT' => 'application/json']));

        self::assertSame(500, $response->getStatusCode());
    }

    #[Test]
    public function aRequestTheLimitRefusesRunsNoProviderOfSharedProps(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
        CountingSharedProps::$calls = 0;
        $app = $this->app(new InertiaConfiguration(version: 'v42', appId: 'shop'), new RateLimitPolicy(1, '1 hour'));
        $page = Request::create('/page', server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => ContractEnvelopeInterface::VERSION . '.v42']);

        $first = $app->handle($page);
        self::assertSame(200, $first->getStatusCode(), (string) $first->getContent());
        self::assertSame('example', json_decode((string) $first->getContent(), true)['props']['tenant'] ?? null);
        self::assertSame(1, CountingSharedProps::$calls);
        $app->terminate($page, $first);

        self::assertSame(429, $app->handle(clone $page)->getStatusCode());
        self::assertSame(1, CountingSharedProps::$calls, 'the refused request did not ask for the shared props');
        self::assertSame('shop', InertiaFactory::getAppId(), 'an error page built with Inertia still has the settings');
        (new Filesystem())->remove(self::APP . '/var');
    }

    #[Test]
    public function theLimitComesBeforeTheProvidersAndTheSettingsBeforeBoth(): void
    {
        $dispatcher = $this->app(new InertiaConfiguration())->container()->get(EventDispatcherRegistrar::SERVICE_ID);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $order = [];

        foreach ($dispatcher->getListeners(KernelEvents::REQUEST) as $listener) {
            if (\is_array($listener) && ($listener[0] instanceof InertiaRequestListener || $listener[0] instanceof RateLimitListener)) {
                $order[$listener[1]] = $dispatcher->getListenerPriority(KernelEvents::REQUEST, $listener);
            }
        }

        self::assertSame(['onSettings' => 384, '__invoke' => 252, 'onSharedProps' => 251], $order);
    }

    private function app(?InertiaConfiguration $inertia, ?RateLimitPolicy $rateLimit = new RateLimitPolicy()): StandaloneApp
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();

        return StandaloneApp::create(projectDir: self::APP, authenticator: NoAuthenticator::None, debug: true, accessDefault: AccessDefault::Public, environment: 'test', rateLimit: $rateLimit, inertia: $inertia);
    }

    /**
     * @return list<class-string>
     */
    private function listenerClasses(StandaloneApp $app): array
    {
        $dispatcher = $app->container()->get(EventDispatcherRegistrar::SERVICE_ID);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $classes = [];

        foreach ($dispatcher->getListeners(KernelEvents::REQUEST) as $listener) {
            if (\is_array($listener) && \is_object($listener[0])) {
                $classes[] = $listener[0]::class;
            }
        }

        return $classes;
    }
}
