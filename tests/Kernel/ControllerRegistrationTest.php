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

use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\ServiceDiscovery;
use Middag\Framework\Tests\Fixture\ControllerDiscovery\src\AttributeController;
use Middag\Framework\Tests\Fixture\ControllerDiscovery\src\InterfaceController;
use Middag\Framework\Tests\Fixture\ControllerDiscovery\src\MethodRouteController;
use Middag\Framework\Tests\Fixture\ControllerDiscovery\src\PlainService;
use Middag\Framework\Tests\Fixture\ControllerDiscovery\src\RouteController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Routing\RouteCollection;
use Middag\Framework\Tests\Fixture\Container\PublishForTestPass;

/**
 * Every controller is a service tagged `controller.service_arguments` (FW-019):
 * discovery registers the classes of `src/`, and `#[AsController]`, `#[Route]`
 * (on the class or on a method) and `ControllerInterface` add the tag by
 * autoconfiguration. A class with none of them is a service without the tag.
 *
 * @internal
 */
#[CoversClass(ServiceDiscovery::class)]
final class ControllerRegistrationTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../Fixture/ControllerDiscovery';

    private const string FIXTURE_NAMESPACE = 'Middag\Framework\Tests\Fixture\ControllerDiscovery\src';

    /**
     * @param class-string $class
     */
    #[Test]
    #[DataProvider('controllers')]
    public function aDiscoveredControllerIsTaggedAsAControllerService(string $class): void
    {
        $definition = $this->container()->getDefinition($class);

        self::assertTrue($definition->hasTag('controller.service_arguments'), $class . ' must carry the controller tag');
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function controllers(): iterable
    {
        yield '#[AsController]' => [AttributeController::class];

        yield '#[Route] on the class' => [RouteController::class];

        yield '#[Route] only on a method' => [MethodRouteController::class];

        yield 'ControllerInterface' => [InterfaceController::class];
    }

    #[Test]
    public function aRouteAttributeAlsoTagsTheClassForRouting(): void
    {
        $container = $this->container();

        self::assertTrue($container->getDefinition(RouteController::class)->hasTag('routing.controller'));
        self::assertTrue($container->getDefinition(MethodRouteController::class)->hasTag('routing.controller'));
        self::assertFalse($container->getDefinition(AttributeController::class)->hasTag('routing.controller'));
    }

    #[Test]
    public function aClassThatIsNoControllerIsNotTagged(): void
    {
        self::assertFalse($this->container()->getDefinition(PlainService::class)->hasTag('controller.service_arguments'));
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(RouteCollection::class, RouteCollection::class);
        ServiceDiscovery::register($container, self::ROOT, self::FIXTURE_NAMESPACE);
        KernelPasses::register($container);
        PublishForTestPass::publish($container, PlainService::class);
        $container->compile();

        return $container;
    }
}
