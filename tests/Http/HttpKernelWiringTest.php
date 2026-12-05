<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http;

use Middag\Framework\Http\Controller\LocatorControllerResolver;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Routing\RedirectingUrlMatcher;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Container\KernelPasses;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Controller\ControllerResolverInterface;
use Symfony\Component\HttpKernel\EventListener\CacheAttributeListener;
use Symfony\Component\HttpKernel\EventListener\ControllerAttributesListener;
use Symfony\Component\HttpKernel\EventListener\ErrorListener;
use Symfony\Component\HttpKernel\EventListener\LocaleListener;
use Symfony\Component\HttpKernel\EventListener\ResponseListener;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RouteCollection;

/**
 * The wiring table of FW-001: the kernel is Symfony's `HttpKernel`, with the
 * service ids, classes and tags of the table, asserted on the container that
 * `KernelPasses::register()` builds.
 *
 * @internal
 */
#[CoversClass(HttpKernelFactory::class)]
final class HttpKernelWiringTest extends TestCase
{
    #[Test]
    public function theKernelIsSymfonysHttpKernelWithHandleAllThrowables(): void
    {
        $container = $this->container();
        $definition = $container->getDefinition('http_kernel');

        self::assertSame(HttpKernel::class, $definition->getClass());
        self::assertTrue($definition->hasTag(HostVisibilityPass::HOST_ENTRY_TAG));
        self::assertTrue($definition->getArgument(4), 'handleAllThrowables');
        self::assertSame('http_kernel', (string) $container->getAlias(HttpKernelInterface::class));
        self::assertFalse($container->getAlias(HttpKernelInterface::class)->isPublic(), 'private until the visibility pass publishes it');

        $container->compile();
        self::assertTrue($container->getAlias(HttpKernelInterface::class)->isPublic(), 'the visibility pass publishes the interface id');
    }

    #[Test]
    public function theRequestStackAndTheControllerResolverAreRegistered(): void
    {
        $container = $this->container();

        self::assertSame(RequestStack::class, $container->getDefinition('request_stack')->getClass());
        self::assertSame('request_stack', (string) $container->getAlias(RequestStack::class));
        self::assertSame(LocatorControllerResolver::class, $container->getDefinition('controller_resolver')->getClass());
        self::assertSame('controller_resolver', (string) $container->getAlias(ControllerResolverInterface::class));
        self::assertTrue($container->hasDefinition('argument_metadata_factory'));
        self::assertTrue($container->hasDefinition('argument_resolver'));
    }

    /**
     * @param class-string $class
     */
    #[Test]
    #[DataProvider('symfonyListeners')]
    public function theSymfonyListenersAreSubscribers(string $id, string $class): void
    {
        $definition = $this->container()->getDefinition($id);

        self::assertSame($class, $definition->getClass());
        self::assertTrue($definition->hasTag('kernel.event_subscriber'));
    }

    /**
     * @return iterable<string, array{string, class-string}>
     */
    public static function symfonyListeners(): iterable
    {
        yield 'router' => ['router_listener', RouterListener::class];

        yield 'exception' => ['exception_listener', ErrorListener::class];

        yield 'response' => ['response_listener', ResponseListener::class];

        yield 'locale' => ['locale_listener', LocaleListener::class];

        yield 'cache' => ['controller.cache_attribute_listener', CacheAttributeListener::class];
    }

    #[Test]
    public function theRouterListenerUsesTheRedirectingMatcher(): void
    {
        $container = $this->container();

        self::assertSame(RedirectingUrlMatcher::class, $container->getDefinition(HttpKernelFactory::URL_MATCHER_ID)->getClass());
        self::assertSame(HttpKernelFactory::URL_MATCHER_ID, (string) $container->getDefinition('router_listener')->getArgument(0));
    }

    #[Test]
    public function theErrorListenerHasNoControllerSoItRendersNothing(): void
    {
        self::assertNull($this->container()->getDefinition('exception_listener')->getArgument(0));
    }

    #[Test]
    public function theControllerAttributesListenerIsRegisteredOnlyWhenTheClassExists(): void
    {
        self::assertSame(
            class_exists(ControllerAttributesListener::class),
            $this->container()->hasDefinition('kernel.controller_attributes_listener'),
        );
    }

    #[Test]
    public function aCompiledContainerBuildsTheKernel(): void
    {
        $container = $this->container();
        $container->compile();

        self::assertInstanceOf(HttpKernel::class, $container->get('http_kernel'));
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(RouteCollection::class, RouteCollection::class);
        KernelPasses::register($container);

        return $container;
    }
}
