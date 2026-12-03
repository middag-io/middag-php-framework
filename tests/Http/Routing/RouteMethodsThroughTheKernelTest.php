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

use Middag\Framework\Http\HttpKernel;
use Middag\Framework\Http\Routing\RouteLoader;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

/**
 * A `#[Route]` that declares no `methods` answers GET (and HEAD, which the
 * matcher allows with GET) and refuses any other method with a 405. A route
 * that declares its methods keeps them.
 *
 * Routes are read by the RouteLoader and dispatched by the HttpKernel.
 *
 * @internal
 */
#[CoversClass(RouteLoader::class)]
final class RouteMethodsThroughTheKernelTest extends TestCase
{
    #[Test]
    #[DataProvider('readMethods')]
    public function aRouteWithoutMethodsAnswersARead(string $method): void
    {
        self::assertSame(200, $this->dispatch($method, '/implicit')->getStatusCode());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function readMethods(): iterable
    {
        yield 'GET' => ['GET'];

        yield 'HEAD' => ['HEAD'];
    }

    #[Test]
    #[DataProvider('writeMethods')]
    public function aRouteWithoutMethodsRefusesAWriteWith405(string $method): void
    {
        $response = $this->dispatch($method, '/implicit');

        self::assertSame(405, $response->getStatusCode());
        self::assertStringNotContainsString('implicit-reached', (string) $response->getBody());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function writeMethods(): iterable
    {
        yield 'POST' => ['POST'];

        yield 'PUT' => ['PUT'];

        yield 'PATCH' => ['PATCH'];

        yield 'DELETE' => ['DELETE'];
    }

    #[Test]
    public function aRouteWithExplicitMethodsKeepsThem(): void
    {
        self::assertSame(200, $this->dispatch('GET', '/explicit')->getStatusCode());
        self::assertSame(200, $this->dispatch('POST', '/explicit')->getStatusCode());
        self::assertSame(405, $this->dispatch('PUT', '/explicit')->getStatusCode());
    }

    #[Test]
    public function aPostOnlyRouteRefusesGet(): void
    {
        self::assertSame(200, $this->dispatch('POST', '/post-only')->getStatusCode());
        self::assertSame(405, $this->dispatch('GET', '/post-only')->getStatusCode());
    }

    private function dispatch(string $method, string $path): ResponseInterface
    {
        $container = new Container();
        $container->set(RouteMethodsFixtureController::class, new RouteMethodsFixtureController());

        $routes = new RouteCollection();
        (new RouteLoader())->loadRoutes($routes, $container, RouteMethodsFixtureController::class);

        $psr17 = new Psr17Factory();
        $kernel = new HttpKernel(
            $container,
            $routes,
            new RequestContext(),
            new HttpFoundationFactory(),
            new PsrHttpFactory($psr17, $psr17, $psr17, $psr17),
        );

        return $kernel->handle(new ServerRequest($method, $path, ['Accept' => 'application/json']));
    }
}

/**
 * @internal
 */
final class RouteMethodsFixtureController
{
    #[Route(path: '/implicit', name: 'route_methods_implicit')]
    public function implicit(): JsonResponse
    {
        return new JsonResponse(['reached' => 'implicit-reached']);
    }

    #[Route(path: '/explicit', name: 'route_methods_explicit', methods: ['GET', 'POST'])]
    public function explicit(): JsonResponse
    {
        return new JsonResponse(['reached' => 'explicit']);
    }

    #[Route(path: '/post-only', name: 'route_methods_post_only', methods: ['POST'])]
    public function postOnly(): JsonResponse
    {
        return new JsonResponse(['reached' => 'post-only']);
    }
}
