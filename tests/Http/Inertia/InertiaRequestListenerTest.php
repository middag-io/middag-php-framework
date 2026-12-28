<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Inertia;

use Closure;
use Middag\Framework\Http\EventListener\DebugMarkListener;
use Middag\Framework\Http\EventListener\RequestIdListener;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Inertia\InertiaAdapter;
use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\Framework\Http\Inertia\InertiaFactory;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Inertia\InertiaRequestListener;
use Middag\Framework\Http\Inertia\InertiaResponse;
use Middag\Framework\Http\Inertia\InertiaVersionManager;
use Middag\Framework\Http\Session\SessionTarget;
use Middag\Framework\Tests\Http\Inertia\Support\InertiaKernel;
use Middag\Ui\Envelope\Contract\ContractEnvelopeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The Inertia request listener is the single writer of the Inertia state.
 *
 * @internal
 */
#[CoversClass(InertiaRequestListener::class)]
#[CoversClass(InertiaConfiguration::class)]
final class InertiaRequestListenerTest extends TestCase
{
    protected function setUp(): void
    {
        $this->clear();
    }

    protected function tearDown(): void
    {
        $this->clear();
    }

    #[Test]
    public function theMainRequestWritesEverything(): void
    {
        $seen = [];
        $kernel = $this->kernel([
            '/page' => static function () use (&$seen): Response {
                $seen = [
                    'version' => InertiaVersionManager::getVersion(),
                    'appId' => InertiaFactory::getAppId(),
                    'bootstrap' => InertiaFactory::getHtmlBootstrap() instanceof Closure,
                    'url' => InertiaAdapter::redirect('dashboard')->getTargetUrl(),
                    'shared' => array_keys(InertiaManager::getShared()),
                    'request' => InertiaFactory::currentRequest()?->getPathInfo(),
                ];

                return new Response('ok');
            },
        ]);

        $kernel->handle(Request::create('/page'));

        self::assertSame(ContractEnvelopeInterface::VERSION . '.v-a', $seen['version']);
        self::assertSame('component-a', $seen['appId']);
        self::assertTrue($seen['bootstrap']);
        self::assertSame('/a/dashboard', $seen['url']);
        self::assertContains('identity', $seen['shared']);
        self::assertSame('/page', $seen['request']);
    }

    #[Test]
    public function everyClosureReceivesTheCurrentRequest(): void
    {
        $seen = [];
        $configuration = new InertiaConfiguration(
            urlGenerator: static function (string $route, array $parameters, Request $request) use (&$seen): string {
                $seen['url'] = $request->getPathInfo();

                return '/' . $route;
            },
            htmlBootstrap: static function (array $page, string $json, string $attribute, Request $request) use (&$seen): Response {
                $seen['bootstrap'] = $request->getPathInfo();

                return new Response($json);
            },
        );
        $kernel = InertiaKernel::build($configuration, [
            '/page' => static function (): InertiaResponse {
                InertiaAdapter::redirect('dashboard');

                return InertiaFactory::render('Page');
            },
        ], sharedProps: ['app.path_props' => ['path' => static fn (Request $request): string => $request->getPathInfo()]]);

        $response = $kernel->handle(Request::create('/page'));

        self::assertSame('/page', $seen['url'] ?? null);
        self::assertSame('/page', $seen['bootstrap'] ?? null);
        self::assertStringContainsString('"path":"/page"', (string) $response->getContent());
    }

    #[Test]
    public function aSubRequestWritesNothing(): void
    {
        InertiaFactory::setAppId('serving');
        InertiaManager::share('identity', 'serving-user');
        $kernel = $this->kernel(['/fragment' => static fn (): Response => new Response('ok')]);

        $kernel->handle(Request::create('/fragment'), HttpKernelInterface::SUB_REQUEST);

        self::assertSame('serving', InertiaFactory::getAppId());
        self::assertSame('serving-user', InertiaManager::getShared()['identity']);
        self::assertFalse($kernel->listener()->hasRecorded());
    }

    #[Test]
    public function aFieldTheComponentDoesNotSetIsNotInherited(): void
    {
        // Another component wrote every field before this one.
        InertiaVersionManager::setVersion('other');
        InertiaFactory::setAppId('other');
        InertiaFactory::setHtmlBootstrap(static fn (): Response => new Response('other'));
        InertiaAdapter::setUrlGenerator(static fn (string $route): string => '/other/' . $route);
        InertiaManager::share('otherProp', 'leak');

        $seen = [];
        $kernel = InertiaKernel::build(new InertiaConfiguration(), [
            '/page' => static function () use (&$seen): Response {
                $seen = [
                    'version' => InertiaVersionManager::getVersion(),
                    'appId' => InertiaFactory::getAppId(),
                    'bootstrap' => InertiaFactory::getHtmlBootstrap(),
                    'shared' => InertiaManager::getShared(),
                ];

                return new Response('ok');
            },
        ]);

        $kernel->handle(Request::create('/page'));

        self::assertSame(ContractEnvelopeInterface::VERSION . '.dev', $seen['version']);
        self::assertSame('app', $seen['appId']);
        self::assertNull($seen['bootstrap']);
        self::assertArrayNotHasKey('otherProp', $seen['shared']);
        $this->expectException(RuntimeException::class);
        InertiaAdapter::redirect('home');
    }

    #[Test]
    public function itRunsBeforeEveryListenerThatCanAnswer(): void
    {
        $kernel = $this->kernel();
        $dispatcher = $kernel->harness->container->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $found = false;

        foreach ($dispatcher->getListeners(KernelEvents::REQUEST) as $listener) {
            $object = \is_array($listener) ? $listener[0] : $listener;
            $priority = $dispatcher->getListenerPriority(KernelEvents::REQUEST, $listener);

            if ($object instanceof InertiaRequestListener) {
                self::assertSame(384, $priority);
                $found = true;

                continue;
            }

            if ($priority > 384) {
                // Above it only listeners that mark the request and never answer.
                self::assertContains($object::class, [RequestIdListener::class, DebugMarkListener::class]);
            }
        }

        self::assertTrue($found);
    }

    #[Test]
    public function theFlashSharedAfterTheListenerSurvives(): void
    {
        $shared = [];
        $kernel = $this->kernel([
            '/page' => static function () use (&$shared): Response {
                $shared = InertiaManager::getShared();

                return new Response('ok');
            },
        ], static function (ContainerBuilder $container): void {
            HttpKernelFactory::registerSession($container, SessionTarget::Standalone, ['mock_storage' => true]);
        });

        $kernel->handle(Request::create('/page'));

        self::assertArrayHasKey('flash', $shared, 'the flash listener (120) runs after the reset (384)');
        self::assertArrayHasKey('errors', $shared);
        self::assertArrayHasKey('identity', $shared);
    }

    #[Test]
    public function theMainRequestPageIsBuiltFromTheReturnedInertiaResponse(): void
    {
        $kernel = $this->kernel([
            '/page' => static fn (): InertiaResponse => InertiaFactory::render('Dashboard', ['n' => 1]),
        ]);

        $response = $kernel->handle(InertiaKernel::inertiaRequest('/page'));

        self::assertSame(200, $response->getStatusCode());
        $page = json_decode((string) $response->getContent(), true);
        self::assertIsArray($page);
        self::assertSame('Dashboard', $page['component']);
        self::assertSame(ContractEnvelopeInterface::VERSION . '.v-a', $page['version']);
        self::assertSame('alice', $page['props']['identity']);
    }

    #[Test]
    public function withoutAConfigurationNothingIsWritten(): void
    {
        $stack = new RequestStack();
        InertiaFactory::bindRequestStack($stack);
        InertiaFactory::setAppId('kept');
        $kernel = InertiaKernel::build(null, ['/page' => static fn (): Response => new Response('ok')]);

        $kernel->handle(Request::create('/page'));

        self::assertSame('kept', InertiaFactory::getAppId());
        self::assertFalse($kernel->listener()->hasRecorded());
    }

    /**
     * Component A: its configuration and one provider of the shared prop `identity`.
     *
     * @param array<string, Closure> $routes
     */
    private function kernel(array $routes = [], ?Closure $configure = null): InertiaKernel
    {
        return InertiaKernel::build($this->configuration(), $routes, $configure, ['app.identity_props' => ['identity' => 'alice']]);
    }

    private function configuration(): InertiaConfiguration
    {
        return new InertiaConfiguration(
            version: 'v-a',
            urlGenerator: static fn (string $route): string => '/a/' . $route,
            htmlBootstrap: static fn (array $page): Response => new Response('<div id="component-a"></div>'),
            appId: 'component-a',
        );
    }

    private function clear(): void
    {
        InertiaAdapter::reset();
        InertiaFactory::reset();
        InertiaVersionManager::reset();
        InertiaManager::flush();
    }
}
