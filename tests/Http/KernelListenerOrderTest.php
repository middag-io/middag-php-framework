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
use Middag\Framework\Tests\Http\Fixture\SerializedTicketDto;
use Middag\Framework\Tests\Http\Support\Host\HostKernel;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The order of one request is fixed by the kernel and the listener priorities:
 * the access gate (128), the route middleware (64), the controller lifecycle
 * (40), then the arguments and the action. A request the gate refuses never
 * reaches any of the later steps, so an anonymous caller gets a 401, not a 422.
 *
 * @internal
 */
#[CoversNothing]
final class KernelListenerOrderTest extends TestCase
{
    /** @var list<string> */
    public static array $log = [];

    protected function setUp(): void
    {
        self::$log = [];
    }

    #[Test]
    public function gateThenMiddlewareThenArguments(): void
    {
        $listeners = $this->dispatcher(true)->getListeners(KernelEvents::CONTROLLER);
        $classes = array_map(static fn (array $listener): string => $listener[0]::class, $listeners);

        $positions = array_map(
            static fn (string $class): false|int => array_search($class, $classes, true),
            [RouteAccessListener::class, RouteMiddlewareListener::class, ControllerLifecycleListener::class],
        );
        self::assertNotContains(false, $positions);
        self::assertSame($this->sorted($positions), $positions, 'gate, middleware, lifecycle, in that order');

        // At runtime: the checker (the gate) runs first, the middleware second, and
        // the arguments are resolved last: an invalid DTO is a 422 only then.
        $response = $this->send(true, ['title' => '']);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['gate:site:manage', 'middleware:before'], self::$log, 'the arguments were resolved after the gate and the middleware, and the action never ran');

        self::$log = [];
        $response = $this->send(true, ['title' => 'Printer on fire']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['gate:site:manage', 'middleware:before', 'action'], self::$log);
    }

    #[Test]
    public function anAnonymousCallerGets401NotAValidationError(): void
    {
        $response = $this->send(false, ['title' => '']);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame([], self::$log, 'no capability check, no middleware, no action');
    }

    /**
     * @param list<int> $positions
     *
     * @return list<int>
     */
    private function sorted(array $positions): array
    {
        sort($positions);

        return $positions;
    }

    private function dispatcher(bool $authenticated): EventDispatcherInterface
    {
        $kernel = $this->kernel($authenticated);
        $dispatcher = $kernel->container->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function send(bool $authenticated, array $body): ResponseInterface
    {
        $request = (new ServerRequest('POST', '/tickets'))
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withParsedBody($body);

        return $this->kernel($authenticated)->handle($request);
    }

    private function kernel(bool $authenticated): HostKernel
    {
        $routes = new RouteCollection();
        $routes->add('store', (new Route('/tickets', ['_controller' => [OrderedTicketController::class, 'store']]))->setMethods(['POST']));

        return HostKernel::build(
            $routes,
            [OrderedTicketController::class],
            [OrderedMiddleware::class],
            static function (ContainerBuilder $container) use ($authenticated): void {
                $container->register(AuthenticatorInterface::class, StubAuthenticator::class)->setArguments([$authenticated])->setPublic(true);
                $container->setDefinition(CapabilityCheckerInterface::class, new Definition(OrderedChecker::class))->setPublic(true);
            },
        );
    }
}

/**
 * @internal
 */
final class OrderedChecker implements CapabilityCheckerInterface
{
    public function isGranted(CapabilityRequirement $requirement): bool
    {
        KernelListenerOrderTest::$log[] = 'gate:' . $requirement->key();

        return true;
    }
}

/**
 * @internal
 */
final class OrderedMiddleware extends AbstractRouteMiddleware
{
    public function before(Request $request): ?Response
    {
        KernelListenerOrderTest::$log[] = 'middleware:before';

        return null;
    }
}

/**
 * @internal
 */
#[Auth(capabilities: ['site:manage'])]
#[Middleware(OrderedMiddleware::class)]
final class OrderedTicketController extends AbstractController
{
    public function store(#[MapRequestPayload] SerializedTicketDto $ticket): JsonResponse
    {
        KernelListenerOrderTest::$log[] = 'action';

        return new JsonResponse(['subject' => $ticket->subject]);
    }
}
