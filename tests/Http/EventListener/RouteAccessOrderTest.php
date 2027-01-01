<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\EventListener;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Middleware;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\EventListener\ControllerLifecycleListener;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\EventListener\RouteMiddlewareListener;
use Middag\Framework\Http\Middleware\AbstractRouteMiddleware;
use Middag\Framework\Tests\Http\Support\ContainerKernel;
use Middag\Framework\Tests\Http\Support\StandaloneSession;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The access gate (`kernel.controller`, 128) runs before the route middleware
 * (64) and before any argument: for a refused caller no middleware `before()`
 * runs, the service the action asks for is never built, and the action never
 * runs. Instrumented through a shared log. With an authenticated caller the
 * order is gate, middleware, argument service, action. What was sent is read as
 * an argument, so after the gate too; the `condition` of a route runs before it.
 *
 * @internal
 */
#[CoversClass(RouteAccessListener::class)]
#[CoversClass(RouteMiddlewareListener::class)]
#[CoversClass(ControllerLifecycleListener::class)]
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
        $response = $this->dispatch(StandaloneSession::authenticator());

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
        $session = StandaloneSession::session();
        $authenticator = StandaloneSession::authenticator($session);
        $authenticator->login(1);

        $response = $this->dispatch($authenticator);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['middleware:before', 'service:construct', 'action'], self::$log);
    }

    #[Test]
    public function aLoggedInUserWithoutTheCapabilityIsRefusedByTheGateBeforeAnyMiddleware(): void
    {
        $session = StandaloneSession::session();
        $authenticator = StandaloneSession::authenticator($session);
        $authenticator->login(1);

        $response = $this->dispatch($authenticator, CapabilityOrderController::class);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['capability:admin:everything'], self::$log, 'the gate asked the checker; no middleware, no service, no action');
    }

    #[Test]
    public function aLoggedInUserWithTheCapabilityGetsGateThenMiddlewareThenArgumentThenAction(): void
    {
        $session = StandaloneSession::session();
        $authenticator = StandaloneSession::authenticator($session);
        $authenticator->login(1);

        CapabilityOrderController::$granted = ['admin:everything'];

        try {
            $response = $this->dispatch($authenticator, CapabilityOrderController::class);
        } finally {
            CapabilityOrderController::$granted = [];
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['capability:admin:everything', 'middleware:before', 'service:construct', 'action'], self::$log);
    }

    #[Test]
    public function theControllerIsBuiltBeforeTheGate(): void
    {
        $response = $this->dispatch(StandaloneSession::authenticator(), ConstructedFirstController::class);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(['controller:construct'], self::$log, 'a refused request still builds the controller, and nothing after it runs');
    }

    /**
     * The body is what the caller controls, so a caller without the login or the
     * capability does not make the application read it.
     */
    #[Test]
    public function whatWasSentIsReadOnlyAfterTheGate(): void
    {
        $session = StandaloneSession::session();
        $authenticator = StandaloneSession::authenticator($session);

        self::assertSame(401, $this->send($authenticator)->getStatusCode());
        self::assertSame([], self::$log, 'nobody is logged in');

        $authenticator->login(1);

        self::assertSame(403, $this->send($authenticator)->getStatusCode());
        self::assertSame(['capability:admin:everything'], self::$log, 'the person has no permission');

        self::$log = [];
        CapabilityOrderController::$granted = ['admin:everything'];

        try {
            $response = $this->send($authenticator);
        } finally {
            CapabilityOrderController::$granted = [];
        }

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['capability:admin:everything', 'middleware:before', 'body:read', 'action:sent'], array_values(array_unique(self::$log)));
    }

    /**
     * It chooses the route, so it runs for a caller that the gate refuses.
     */
    #[Test]
    public function theConditionOfARouteRunsBeforeTheGate(): void
    {
        $condition = "request.headers.get('X-Flag') == '1'";

        self::assertSame(404, $this->dispatch(StandaloneSession::authenticator(), condition: $condition)->getStatusCode());
        self::assertSame(401, $this->dispatch(StandaloneSession::authenticator(), condition: $condition, headers: ['X-Flag' => '1'])->getStatusCode());
    }

    private function send(AuthenticatorInterface $authenticator): Response
    {
        $routes = new RouteCollection();
        $routes->add('sent', new Route('/sent', ['_controller' => [SentBodyController::class, 'store']], methods: ['POST']));

        $kernel = ContainerKernel::build(
            $routes,
            [SentBodyController::class],
            services: [AccessOrderMiddleware::class],
            instances: [AuthenticatorInterface::class => $authenticator, CapabilityCheckerInterface::class => new OrderCapabilityChecker()],
        );

        $server = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/sent', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        return $kernel->kernel()->handle(new class([], [], [], [], [], $server, '{"title":"sent"}') extends Request {
            public function getContent(bool $asResource = false): mixed
            {
                RouteAccessOrderTest::$log[] = 'body:read';

                return parent::getContent($asResource);
            }
        });
    }

    /**
     * @param class-string          $controller
     * @param array<string, string> $headers
     */
    private function dispatch(?AuthenticatorInterface $authenticator, string $controller = AccessOrderController::class, string $condition = '', array $headers = []): ResponseInterface
    {
        $routes = new RouteCollection();
        $routes->add('gated', new Route('/gated', ['_controller' => [$controller, 'show']], condition: $condition));

        $instances = $authenticator instanceof AuthenticatorInterface ? [AuthenticatorInterface::class => $authenticator] : [];

        if (CapabilityOrderController::class === $controller) {
            $instances[CapabilityCheckerInterface::class] = new OrderCapabilityChecker();
        }

        $kernel = ContainerKernel::build(
            $routes,
            [$controller],
            services: [AccessOrderMiddleware::class, AccessOrderService::class],
            instances: $instances,
            // The test that binds no authenticator has the runtime refusal of
            // the missing port as its subject, which the boot check refuses first.
            accessBootCheck: $authenticator instanceof AuthenticatorInterface,
        );

        return $kernel->handle(new ServerRequest('GET', '/gated', ['Accept' => 'application/json'] + $headers));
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

/**
 * A capability checker that records what the gate asks and grants what the test
 * lists in {@see CapabilityOrderController::$granted}.
 *
 * @internal
 */
final class OrderCapabilityChecker implements CapabilityCheckerInterface
{
    public function isGranted(CapabilityRequirement $requirement): bool
    {
        RouteAccessOrderTest::$log[] = 'capability:' . $requirement->key();

        return in_array($requirement->key(), CapabilityOrderController::$granted, true);
    }
}

/**
 * @internal
 */
#[Auth(capabilities: ['admin:everything'])]
#[Middleware(AccessOrderMiddleware::class)]
final class CapabilityOrderController extends AbstractController
{
    /** @var list<string> */
    public static array $granted = [];

    public function show(AccessOrderService $service): JsonResponse
    {
        RouteAccessOrderTest::$log[] = 'action';

        return new JsonResponse(['ok' => true]);
    }
}

/**
 * @internal
 */
final readonly class SentBodyDto
{
    public function __construct(public string $title) {}
}

/**
 * @internal
 */
#[Auth(capabilities: ['admin:everything'])]
#[Middleware(AccessOrderMiddleware::class)]
final class SentBodyController extends AbstractController
{
    public function store(#[MapRequestPayload] SentBodyDto $dto): JsonResponse
    {
        RouteAccessOrderTest::$log[] = 'action:' . $dto->title;

        return new JsonResponse(['ok' => true]);
    }
}

/**
 * Logs its construction, which the kernel does before the gate decides.
 *
 * @internal
 */
#[Auth]
final class ConstructedFirstController extends AbstractController
{
    public function __construct()
    {
        RouteAccessOrderTest::$log[] = 'controller:construct';
    }

    public function show(): JsonResponse
    {
        RouteAccessOrderTest::$log[] = 'action';

        return new JsonResponse(['ok' => true]);
    }
}
