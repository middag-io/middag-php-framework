<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\EventListener;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Middleware;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\EventListener\RouteMiddlewareListener;
use Middag\Framework\Http\Middleware\AbstractRouteMiddleware;
use Middag\Framework\Http\Session\ArraySession;
use Middag\Framework\Tests\Http\Support\ContainerKernel;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The access gate (`kernel.controller`, 128) runs before the route middleware
 * (64) and before any argument: for a refused caller no middleware `before()`
 * runs, the service the action asks for is never built, and the action never
 * runs. Instrumented through a shared log. With an authenticated caller the
 * order is gate, middleware, argument service, action.
 *
 * @internal
 */
#[CoversClass(RouteAccessListener::class)]
#[CoversClass(RouteMiddlewareListener::class)]
final class RouteAccessOrderTest extends TestCase
{
    /** @var list<string> */
    public static array $log = [];

    protected function setUp(): void
    {
        self::$log = [];
    }

    #[Test]
    public function aRefusedCallerReachesNoMiddlewareNoArgumentServiceNoAction(): void
    {
        $response = $this->dispatch(new SessionAuthenticator(new ArraySession()));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame([], self::$log, 'no middleware, no service construction, no action');
    }

    #[Test]
    public function withNoAuthenticatorTheGateStillRefusesBeforeAnything(): void
    {
        $response = $this->dispatch(null);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame([], self::$log);
    }

    #[Test]
    public function anAuthenticatedCallerGetsGateThenMiddlewareThenArgumentThenAction(): void
    {
        $session = new ArraySession();
        $authenticator = new SessionAuthenticator($session);
        $authenticator->login(1);

        $response = $this->dispatch($authenticator);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['middleware:before', 'service:construct', 'action'], self::$log);
    }

    private function dispatch(?AuthenticatorInterface $authenticator): ResponseInterface
    {
        $routes = new RouteCollection();
        $routes->add('gated', new Route('/gated', ['_controller' => [AccessOrderController::class, 'show']]));

        $kernel = ContainerKernel::build(
            $routes,
            [AccessOrderController::class],
            services: [AccessOrderMiddleware::class, AccessOrderService::class],
            instances: $authenticator instanceof AuthenticatorInterface ? [AuthenticatorInterface::class => $authenticator] : [],
        );

        return $kernel->handle(new ServerRequest('GET', '/gated', ['Accept' => 'application/json']));
    }
}

/**
 * @internal
 */
final class AccessOrderService
{
    public function __construct()
    {
        RouteAccessOrderTest::$log[] = 'service:construct';
    }
}

/**
 * @internal
 */
final class AccessOrderMiddleware extends AbstractRouteMiddleware
{
    public function before(Request $request): ?Response
    {
        RouteAccessOrderTest::$log[] = 'middleware:before';

        return null;
    }
}

/**
 * @internal
 */
#[Auth]
#[Middleware(AccessOrderMiddleware::class)]
final class AccessOrderController extends AbstractController
{
    public function show(AccessOrderService $service): JsonResponse
    {
        RouteAccessOrderTest::$log[] = 'action';

        return new JsonResponse(['ok' => true]);
    }
}
