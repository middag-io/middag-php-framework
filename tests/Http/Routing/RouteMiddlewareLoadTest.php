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
use Middag\Framework\Http\Attribute\Middleware;
use Middag\Framework\Http\Contract\RouteMiddlewareInterface;
use Middag\Framework\Http\Routing\RouteLoader;
use Middag\Framework\Tests\Http\Routing\Support\ControllerServices;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * A route middleware that cannot run is a load-time failure that names the
 * route and the class: an unknown id, a class that is not a route middleware,
 * and, with a container builder, a class nobody registered as a service.
 *
 * @internal
 */
#[CoversClass(RouteLoader::class)]
final class RouteMiddlewareLoadTest extends TestCase
{
    #[Test]
    public function anUnknownMiddlewareFailsNamingTheRouteAndTheId(): void
    {
        $failure = $this->loadFailure(UnknownMiddlewareController::class, ControllerServices::builder(UnknownMiddlewareController::class));

        self::assertStringContainsString('unknown_mw', $failure);
        self::assertStringContainsString('No\Such\Middleware', $failure);
        self::assertStringContainsString('does not exist', $failure);
    }

    #[Test]
    public function aClassThatIsNotARouteMiddlewareFailsNamingTheRouteAndTheClass(): void
    {
        $failure = $this->loadFailure(WrongTypeMiddlewareController::class, ControllerServices::builder(WrongTypeMiddlewareController::class));

        self::assertStringContainsString('wrong_type_mw', $failure);
        self::assertStringContainsString(stdClass::class, $failure);
        self::assertStringContainsString('must implement', $failure);
    }

    #[Test]
    public function aMiddlewareThatIsNotAServiceFailsNamingTheRouteAndTheClass(): void
    {
        $failure = $this->loadFailure(UnregisteredMiddlewareController::class, ControllerServices::builder(UnregisteredMiddlewareController::class));

        self::assertStringContainsString('unregistered_mw', $failure);
        self::assertStringContainsString(UnregisteredRouteMiddleware::class, $failure);
        self::assertStringContainsString('not a service', $failure);
    }

    #[Test]
    public function aRegisteredMiddlewareLoads(): void
    {
        $container = ControllerServices::builder(UnregisteredMiddlewareController::class);
        $container->register(UnregisteredRouteMiddleware::class, UnregisteredRouteMiddleware::class);

        $routes = new RouteCollection();
        (new RouteLoader())->loadRoutes($routes, $container, UnregisteredMiddlewareController::class);

        self::assertNotNull($routes->get('unregistered_mw'));
    }

    /**
     * @param class-string $controller
     */
    private function loadFailure(string $controller, ContainerBuilder $container): string
    {
        try {
            (new RouteLoader())->loadRoutes(new RouteCollection(), $container, $controller);
        } catch (LogicException $logicException) {
            return $logicException->getMessage();
        }

        self::fail('The route should fail to load.');
    }
}

/**
 * @internal
 */
final class UnknownMiddlewareController
{
    #[Route('/unknown', name: 'unknown_mw')]
    #[Middleware('No\Such\Middleware')]
    public function action(): Response
    {
        return new Response('x');
    }
}

/**
 * @internal
 */
final class WrongTypeMiddlewareController
{
    #[Route('/wrong', name: 'wrong_type_mw')]
    #[Middleware(stdClass::class)]
    public function action(): Response
    {
        return new Response('x');
    }
}

/**
 * @internal
 */
final class UnregisteredMiddlewareController
{
    #[Route('/unregistered', name: 'unregistered_mw')]
    #[Middleware(UnregisteredRouteMiddleware::class)]
    public function action(): Response
    {
        return new Response('x');
    }
}

/**
 * @internal
 */
final class UnregisteredRouteMiddleware implements RouteMiddlewareInterface
{
    public function before(Request $request): ?Response
    {
        return null;
    }

    public function after(Request $request, Response $response): Response
    {
        return $response;
    }
}
