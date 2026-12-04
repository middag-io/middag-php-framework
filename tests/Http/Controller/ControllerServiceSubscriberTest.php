<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Controller;

use LogicException;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\Session\FlashBag;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\ServiceSubscriberInterface;

/**
 * The controller base as Symfony's `AbstractController`: a service subscriber
 * whose helpers read only the subscribed ids, through a `container()` that
 * fails loudly without a container.
 *
 * @internal
 */
#[CoversClass(AbstractController::class)]
final class ControllerServiceSubscriberTest extends TestCase
{
    #[Test]
    public function theBaseSubscribesTheServicesItsHelpersRead(): void
    {
        self::assertInstanceOf(ServiceSubscriberInterface::class, new SubscriberController());
        self::assertSame(
            [
                UrlGeneratorInterface::class => '?' . UrlGeneratorInterface::class,
                RequestStack::class => '?' . RequestStack::class,
                FlashBag::class => '?' . FlashBag::class,
            ],
            AbstractController::getSubscribedServices(),
        );
    }

    #[Test]
    public function containerThrowsALogicExceptionWithoutAContainer(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('is not registered as a service subscriber');

        (new SubscriberController())->exposeContainer();
    }

    #[Test]
    public function setContainerReturnsThePreviousContainer(): void
    {
        $controller = new SubscriberController();
        $first = $this->emptyContainer();
        $second = $this->emptyContainer();

        self::assertNull($controller->setContainer($first));
        self::assertSame($first, $controller->setContainer($second));
        self::assertSame($second, $controller->exposeContainer());
    }

    #[Test]
    public function aSubscriberControllerGetsALocatorOfTheSubscribedIdsOnly(): void
    {
        $container = new ContainerBuilder();
        $container->register(RequestStack::class, RequestStack::class);
        $container->register('unrelated.service', RequestStack::class);
        $container->register(SubscriberController::class, SubscriberController::class)
            ->setPublic(true)
            ->addTag('container.service_subscriber')
            ->addMethodCall('setContainer', [new Reference(ContainerInterface::class)]);
        $container->compile();

        $controller = $container->get(SubscriberController::class);
        self::assertInstanceOf(SubscriberController::class, $controller);
        $locator = $controller->exposeContainer();

        self::assertTrue($locator->has(RequestStack::class));
        self::assertFalse($locator->has(UrlGeneratorInterface::class));
        self::assertFalse($locator->has('unrelated.service'));
    }

    private function emptyContainer(): ContainerInterface
    {
        return new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new RuntimeException('Unbound service: ' . $id);
            }

            public function has(string $id): bool
            {
                return false;
            }
        };
    }
}

/**
 * @internal
 */
final class SubscriberController extends AbstractController
{
    public function exposeContainer(): ContainerInterface
    {
        return $this->container();
    }
}
