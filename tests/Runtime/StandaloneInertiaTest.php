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
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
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

    private function app(?InertiaConfiguration $inertia): StandaloneApp
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();

        return StandaloneApp::create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test', inertia: $inertia);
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
