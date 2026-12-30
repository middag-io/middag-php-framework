<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Session;

use InvalidArgumentException;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Session\FlashedErrors;
use Middag\Framework\Http\Session\HostSession;
use Middag\Framework\Http\Session\HostSessionStorage;
use Middag\Framework\Http\Session\RequestSessionListener;
use Middag\Framework\Http\Session\SaveSessionListener;
use Middag\Framework\Http\Session\SessionCacheControlListener;
use Middag\Framework\Http\Session\SessionTarget;
use Middag\Framework\Tests\Fixture\Container\PublishForTestPass;
use Middag\Framework\Tests\Http\Session\Fixture\ArrayHostSessionStorage;
use Middag\Framework\Tests\Http\Support\ContainerKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Flash\AutoExpireFlashBag;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * `HttpKernelFactory::registerSession()`: one `Session` service, the listeners
 * of the target, the session keys as options and the gate bound to the session.
 *
 * @internal
 */
#[CoversClass(HttpKernelFactory::class)]
final class SessionRegistrationTest extends TestCase
{
    protected function setUp(): void
    {
        InertiaManager::flush();
    }

    protected function tearDown(): void
    {
        InertiaManager::flush();
    }

    #[Test]
    public function theStandaloneKeysAreTheDefaultsAndAreExposedAsParameters(): void
    {
        $container = $this->container(SessionTarget::Standalone, ['mock_storage' => true]);

        $this->assertSame('_symfony_flashes', $container->getParameter('middag.session.flash_key'));
        $this->assertSame('_sf2_attributes', $container->getParameter('middag.session.attributes_key'));
        $this->assertSame(FlashedErrors::DEFAULT_KEY, $container->getParameter('middag.session.errors_key'));
        $this->assertSame('_csrf', $container->getParameter('middag.session.csrf_namespace'));
    }

    #[Test]
    public function aHostPassesItsOwnKeysWithoutChangingAClass(): void
    {
        $container = $this->container(SessionTarget::Standalone, [
            'mock_storage' => true,
            'flash_key' => 'component_flash',
            'errors_key' => 'component_errors',
            'csrf_namespace' => 'component_csrf',
        ]);

        $this->assertSame('component_flash', $container->getParameter('middag.session.flash_key'));
        $this->assertSame('component_errors', $container->getParameter('middag.session.errors_key'));
        $this->assertSame('component_csrf', $container->getParameter('middag.session.csrf_namespace'));
    }

    #[Test]
    public function theKeysTheHostSetBeforeTheKernelRegistrationAreKept(): void
    {
        $container = new ContainerBuilder();
        HttpKernelFactory::registerSession($container, SessionTarget::Standalone, ['mock_storage' => true, 'errors_key' => 'early']);
        $container->setParameter('kernel.debug', false);
        HttpKernelFactory::register($container);

        $this->assertSame('early', $container->getParameter('middag.session.errors_key'));
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aKeyOfTheWrongTypeAndAnUnknownOptionAreRefused(): void
    {
        foreach ([['errors_key' => ''], ['flash_key' => 1], ['nope' => true], ['flash_bag' => stdClass::class]] as $options) {
            try {
                HttpKernelFactory::registerSession(new ContainerBuilder(), SessionTarget::Standalone, $options);
                $this->fail('the option must be refused: ' . json_encode($options));
            } catch (InvalidArgumentException) {
            }
        }
    }

    #[Test]
    public function theStandaloneTargetRegistersTheThreeListenersAndTheSaveStep(): void
    {
        $container = $this->container(SessionTarget::Standalone, ['mock_storage' => true]);

        foreach ([RequestSessionListener::class, SaveSessionListener::class, SessionCacheControlListener::class] as $class) {
            $this->assertTrue($this->hasListener($container, $class), $class);
        }
    }

    #[Test]
    public function aHostTargetRegistersNoSaveStepButKeepsTheCacheControl(): void
    {
        $container = $this->container(SessionTarget::Host);

        $this->assertFalse($this->hasListener($container, SaveSessionListener::class), 'the host owns the write and the close');
        $this->assertTrue($this->hasListener($container, SessionCacheControlListener::class));
        $this->assertTrue($this->hasListener($container, RequestSessionListener::class));
    }

    #[Test]
    public function theSessionServiceIsOneInstanceBuiltOnFirstUse(): void
    {
        $kernel = $this->kernel(SessionTarget::Standalone, ['mock_storage' => true]);

        $first = $kernel->container->get(HttpKernelFactory::SESSION_ID);
        $second = $kernel->container->get(SessionInterface::class);

        $this->assertInstanceOf(Session::class, $first);
        $this->assertSame($first, $second);
    }

    #[Test]
    public function aHostTargetBuildsAHostSessionOverTheAdaptersStorage(): void
    {
        $kernel = $this->kernel(SessionTarget::Host, [], static function (ContainerBuilder $container): void {
            $container->register('test.host_storage', ArrayHostSessionStorage::class)->setPublic(true);
            $container->setAlias(HostSessionStorage::class, 'test.host_storage')->setPublic(true);
        });

        $this->assertInstanceOf(HostSession::class, $kernel->container->get(HttpKernelFactory::SESSION_ID));
    }

    #[Test]
    public function theAutoExpireBagIsAnOption(): void
    {
        $kernel = $this->kernel(SessionTarget::Standalone, ['mock_storage' => true, 'flash_bag' => AutoExpireFlashBag::class]);

        $session = $kernel->container->get(HttpKernelFactory::SESSION_ID);
        $this->assertInstanceOf(Session::class, $session);
        $this->assertInstanceOf(AutoExpireFlashBag::class, $session->getFlashBag());
    }

    #[Test]
    public function aFlashAddedOnOneRequestIsSharedOnTheNextAndAUsedSessionIsPrivate(): void
    {
        $kernel = $this->kernel(SessionTarget::Standalone, ['mock_storage' => true], null, static function (Request $request): Response {
            $request->getSession()->getFlashBag()->add('success', 'a');
            $request->getSession()->getFlashBag()->add('success', 'b');

            return new Response('added');
        });

        $first = $kernel->kernel()->handle(Request::create('/flash'), HttpKernelInterface::MAIN_REQUEST, true);
        $this->assertStringContainsString('private', (string) $first->headers->get('Cache-Control'));

        $second = Request::create('/read');
        $second->cookies->set('MOCKSESSID', 'previous');
        $kernel->kernel()->handle($second, HttpKernelInterface::MAIN_REQUEST, true);

        $this->assertSame('{"success":["a","b"]}', json_encode(InertiaManager::getShared()['flash'](), \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function theGateIsBoundToTheSessionAndAGetOfAPublicRouteDoesNotNeedAToken(): void
    {
        $kernel = $this->kernel(SessionTarget::Standalone, ['mock_storage' => true]);

        $response = $kernel->kernel()->handle(Request::create('/read'), HttpKernelInterface::MAIN_REQUEST, true);

        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * @param array<string, mixed> $options
     */
    private function container(SessionTarget $target, array $options = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        HttpKernelFactory::register($container);
        HttpKernelFactory::registerSession($container, $target, $options);

        return $container;
    }

    private function hasListener(ContainerBuilder $container, string $class): bool
    {
        foreach ($container->getDefinitions() as $definition) {
            if ($definition->getClass() === $class && $definition->hasTag('kernel.event_listener')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed>                  $options
     * @param null|callable(ContainerBuilder): void $configure
     * @param null|callable(Request): Response      $flashAction
     */
    private function kernel(SessionTarget $target, array $options, ?callable $configure = null, ?callable $flashAction = null): ContainerKernel
    {
        $routes = new RouteCollection();
        $routes->add('read', new Route('/read', ['_controller' => static fn (): Response => new Response('read')]));

        if (null !== $flashAction) {
            $routes->add('flash', new Route('/flash', ['_controller' => $flashAction(...)]));
        }

        return ContainerKernel::build(
            $routes,
            configure: static function (ContainerBuilder $container) use ($target, $options, $configure): void {
                if (null !== $configure) {
                    $configure($container);
                }

                HttpKernelFactory::registerSession($container, $target, $options);
                PublishForTestPass::publish($container, SessionInterface::class);
            },
        );
    }
}
