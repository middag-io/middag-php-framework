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
use Middag\Framework\Http\Controller\LocatorControllerResolver;
use Middag\Framework\Http\Routing\RouteLoader;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\ContainerlessController;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\Greeter;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\ProbeController;
use Middag\Framework\Tests\Http\Routing\Support\ControllerServices;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * @internal
 */
#[CoversClass(LocatorControllerResolver::class)]
final class LocatorControllerResolverTest extends TestCase
{
    #[Test]
    public function resolvesAControllerFromTheLocator(): void
    {
        $controller = new ProbeController();
        $resolver = new LocatorControllerResolver(new ServiceLocator([ProbeController::class => static fn (): ProbeController => $controller]));

        $callable = $resolver->getController(new Request(attributes: ['_controller' => ProbeController::class . '::route']));

        self::assertIsArray($callable);
        self::assertSame($controller, $callable[0]);
        self::assertSame('route', $callable[1]);
    }

    #[Test]
    public function aLeadingBackslashIsIgnored(): void
    {
        $controller = new ProbeController();
        $resolver = new LocatorControllerResolver(new ServiceLocator([ProbeController::class => static fn (): ProbeController => $controller]));

        $callable = $resolver->getController(new Request(attributes: ['_controller' => '\\' . ProbeController::class . '::route']));

        self::assertIsArray($callable);
        self::assertSame($controller, $callable[0]);
    }

    #[Test]
    public function aClassThatIsNotInTheLocatorIsRefusedNamingTheClassAndTellingToRegisterIt(): void
    {
        $resolver = new LocatorControllerResolver(new ServiceLocator([]));

        try {
            $resolver->getController(new Request(attributes: ['_controller' => Greeter::class . '::greet']));
            self::fail('An unregistered class must not be instantiated with new.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString(Greeter::class, $logicException->getMessage());
            self::assertStringContainsString('registered as a service', $logicException->getMessage());
        }
    }

    #[Test]
    public function anInvokableClassThatIsNotInTheLocatorIsRefusedToo(): void
    {
        $resolver = new LocatorControllerResolver(new ServiceLocator([]));

        $this->expectException(LogicException::class);

        $resolver->getController(new Request(attributes: ['_controller' => ProbeController::class]));
    }

    #[Test]
    public function aBaseClassControllerWithoutAContainerIsRefused(): void
    {
        $resolver = new LocatorControllerResolver(new ServiceLocator([ContainerlessController::class => static fn (): ContainerlessController => new ContainerlessController()]));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('has no container set');

        $resolver->getController(new Request(attributes: ['_controller' => ContainerlessController::class . '::action']));
    }

    #[Test]
    public function aBaseClassControllerThatHasAContainerIsAccepted(): void
    {
        $controller = new ContainerlessController();
        $controller->setContainer(new ServiceLocator([]));

        $resolver = new LocatorControllerResolver(new ServiceLocator([ContainerlessController::class => static fn (): ContainerlessController => $controller]));

        $callable = $resolver->getController(new Request(attributes: ['_controller' => ContainerlessController::class . '::action']));

        self::assertIsArray($callable);
        self::assertSame($controller, $callable[0]);
    }

    /**
     * Symfony's resolver would return `Class::method` for a static action of a
     * class it cannot build, so the resolver cannot refuse it; the route loader
     * does, naming the route.
     */
    #[Test]
    public function aStaticActionIsRefusedAtRouteLoad(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Route "static_action": the action');

        (new RouteLoader())->loadRoutes(new RouteCollection(), ControllerServices::builder(StaticActionController::class), StaticActionController::class);
    }

    #[Test]
    public function aClosureIsReturnedAsIs(): void
    {
        $closure = static fn (): string => 'x';
        $resolver = new LocatorControllerResolver(new ServiceLocator([]));

        self::assertSame($closure, $resolver->getController(new Request(attributes: ['_controller' => $closure])));
    }
}

/**
 * @internal
 */
final class StaticActionController
{
    #[Route('/static', name: 'static_action')]
    public static function action(): Response
    {
        return new Response('static');
    }
}
