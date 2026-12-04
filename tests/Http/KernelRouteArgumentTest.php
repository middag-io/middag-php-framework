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

use LogicException;
use Middag\Framework\Http\ArgumentResolver\RouteScalarValueResolver;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Route parameters reach the handler as Symfony's argument resolution passes
 * them: by name, coerced to the declared scalar type, and a value that cannot
 * be coerced is a 404. A closure takes the request and route values; a service
 * is injected into a controller service, and a closure that asks for one is an
 * explicit error.
 *
 * @internal
 */
#[CoversClass(RouteScalarValueResolver::class)]
final class KernelRouteArgumentTest extends TestCase
{
    #[Test]
    public function aNumericRouteValueIsCoercedToTheIntArgument(): void
    {
        $response = $this->kernel($this->controllerRoute())->handle(new ServerRequest('GET', '/users/06'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"id":6}', (string) $response->getBody());
    }

    #[Test]
    public function aRouteValueThatIsNotAnIntIsNotFound(): void
    {
        $response = $this->kernel($this->controllerRoute())->handle(new ServerRequest('GET', '/users/abc'));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringNotContainsString('"id":0', (string) $response->getBody());
    }

    #[Test]
    public function aClosureReceivesItsRouteParametersByNameDespiteRouteDefaults(): void
    {
        // The match result lists the route defaults before the placeholders, so
        // a positional spread handed `_format` to $id and `_locale` to $slug.
        $routes = new RouteCollection();
        $routes->add('post_show', new Route('/posts/{id}/{slug}', [
            '_controller' => static fn (string $slug, int $id): JsonResponse => new JsonResponse(['id' => $id, 'slug' => $slug]),
            '_format' => 'json',
            '_locale' => 'en',
        ]));

        $response = $this->kernel($routes)->handle(new ServerRequest('GET', '/posts/7/hello'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"id":7,"slug":"hello"}', (string) $response->getBody());
    }

    #[Test]
    public function aControllerServiceCanReceiveTheRequestAndAService(): void
    {
        $routes = new RouteCollection();
        $routes->add('echo', new Route('/echo/{id}', ['_controller' => [KernelRouteArgumentProbe::class, 'echo']]));

        $response = $this->kernel($routes)->handle(new ServerRequest('GET', '/echo/3'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"route":"echo","service":"probe-service","id":3}', (string) $response->getBody());
    }

    #[Test]
    public function aClosureCanReceiveTheRequest(): void
    {
        $routes = new RouteCollection();
        $routes->add('echo', new Route('/echo/{id}', [
            '_controller' => static fn (Request $request, int $id): JsonResponse => new JsonResponse([
                'route' => $request->attributes->get('_route'),
                'id' => $id,
            ]),
        ]));

        $response = $this->kernel($routes)->handle(new ServerRequest('GET', '/echo/3'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"route":"echo","id":3}', (string) $response->getBody());
    }

    #[Test]
    public function aClosureThatAsksForAServiceIsAnExplicitLogicException(): void
    {
        $routes = new RouteCollection();
        $routes->add('echo', new Route('/echo/{id}', [
            '_controller' => static fn (KernelRouteArgumentService $service, int $id): JsonResponse => new JsonResponse(['service' => $service->name, 'id' => $id]),
        ]));

        $body = json_decode((string) $this->kernel($routes, true)->handle(
            (new ServerRequest('GET', '/echo/3'))->withHeader('Accept', 'application/json'),
        )->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($body);
        self::assertTrue(is_a((string) ($body['debug']['exception'] ?? ''), LogicException::class, true), 'a LogicException');
        self::assertStringContainsString(KernelRouteArgumentService::class, (string) ($body['debug']['message'] ?? ''));
    }

    #[Test]
    public function aClosureRouteValueThatIsNotAnIntIsNotFound(): void
    {
        $routes = new RouteCollection();
        $routes->add('closure_show', new Route('/items/{id}', [
            '_controller' => static fn (int $id): JsonResponse => new JsonResponse(['id' => $id]),
        ]));

        $response = $this->kernel($routes)->handle(new ServerRequest('GET', '/items/abc'));

        self::assertSame(404, $response->getStatusCode());
    }

    #[Test]
    public function aClosureParameterThatMatchesNoRouteValueUsesItsDefault(): void
    {
        $routes = new RouteCollection();
        $routes->add('page', new Route('/page', [
            '_controller' => static fn (int $page = 1): JsonResponse => new JsonResponse(['page' => $page]),
            '_format' => 'html',
        ]));

        $response = $this->kernel($routes)->handle(new ServerRequest('GET', '/page'));

        self::assertSame('{"page":1}', (string) $response->getBody());
    }

    private function controllerRoute(): RouteCollection
    {
        $routes = new RouteCollection();
        $routes->add('user_show', new Route('/users/{id}', ['_controller' => [KernelRouteArgumentProbe::class, 'show']]));

        return $routes;
    }

    private function kernel(RouteCollection $routes, bool $debug = false): KernelHarness
    {
        $harness = KernelHarness::create()->debug($debug)->controller(KernelRouteArgumentProbe::class);

        foreach ($routes->all() as $name => $route) {
            $harness->withRoute($name, $route);
        }

        return $harness->build(static function (ContainerBuilder $container): void {
            $container->register(KernelRouteArgumentService::class, KernelRouteArgumentService::class)
                ->setArguments(['probe-service']);
        });
    }
}

/**
 * @internal
 */
final class KernelRouteArgumentProbe
{
    public function show(int $id): JsonResponse
    {
        return new JsonResponse(['id' => $id]);
    }

    public function echo(Request $request, KernelRouteArgumentService $service, int $id): JsonResponse
    {
        return new JsonResponse([
            'route' => $request->attributes->get('_route'),
            'service' => $service->name,
            'id' => $id,
        ]);
    }
}

final readonly class KernelRouteArgumentService
{
    public function __construct(public string $name) {}
}
