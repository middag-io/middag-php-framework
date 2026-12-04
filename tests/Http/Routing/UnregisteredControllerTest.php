<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Routing;

use LogicException;
use Middag\Framework\Http\Routing\RouteLoader;
use Middag\Framework\Tests\Http\Routing\Support\ControllerServices;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * FW-019: a routed controller that is not a service fails when its routes load
 * (not on the first request), with a `LogicException` that names the class. The
 * loader registers nothing, so a compiled container gives the same error and not
 * Symfony's `BadMethodCallException`. A static action fails too.
 *
 * @internal
 */
#[CoversClass(RouteLoader::class)]
final class UnregisteredControllerTest extends TestCase
{
    #[Test]
    public function unregisteredClass(): void
    {
        $routes = new RouteCollection();

        try {
            (new RouteLoader())->loadRoutes($routes, ControllerServices::builder(), UnregisteredRoutedController::class);
            self::fail('A routed controller that is not a service must fail at route load.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString(UnregisteredRoutedController::class, $logicException->getMessage());
            self::assertStringContainsString('controller.service_arguments', $logicException->getMessage());
        }

        self::assertCount(0, $routes, 'no route of the unregistered controller is added');
    }

    #[Test]
    public function aCompiledContainerGivesTheSameLogicExceptionAndNoNewDefinition(): void
    {
        $container = new ContainerBuilder();
        $container->compile();

        try {
            (new RouteLoader())->loadRoutes(new RouteCollection(), $container, UnregisteredRoutedController::class);
            self::fail('Expected a LogicException.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString(UnregisteredRoutedController::class, $logicException->getMessage());
        }
    }

    #[Test]
    public function theControllerLocatorIsEnoughForARegisteredController(): void
    {
        $locator = new ServiceLocator([RegisteredRoutedController::class => static fn (): RegisteredRoutedController => new RegisteredRoutedController()]);
        $routes = new RouteCollection();

        (new RouteLoader())->loadRoutes($routes, $locator, RegisteredRoutedController::class);

        self::assertNotNull($routes->get('registered_routed'));
    }

    #[Test]
    public function staticAction(): void
    {
        try {
            (new RouteLoader())->loadRoutes(new RouteCollection(), ControllerServices::builder(StaticRoutedController::class), StaticRoutedController::class);
            self::fail('A static action must fail at route load.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('Route "static_routed"', $logicException->getMessage());
            self::assertStringContainsString(StaticRoutedController::class, $logicException->getMessage());
            self::assertStringContainsString('static', $logicException->getMessage());
        }
    }
}

/**
 * @internal
 */
final class UnregisteredRoutedController
{
    #[Route('/unregistered', name: 'unregistered_routed')]
    public function action(): Response
    {
        return new Response('x');
    }
}

/**
 * @internal
 */
final class RegisteredRoutedController
{
    #[Route('/registered', name: 'registered_routed')]
    public function action(): Response
    {
        return new Response('x');
    }
}

/**
 * @internal
 */
final class StaticRoutedController
{
    #[Route('/static', name: 'static_routed')]
    public static function action(): Response
    {
        return new Response('x');
    }
}
