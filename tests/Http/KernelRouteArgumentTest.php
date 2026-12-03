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

use Middag\Framework\Http\HttpKernel;
use Middag\Framework\Http\Resolver\MethodParameterResolver;
use Middag\Framework\Http\Resolver\RouteParameterResolver;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Route parameters reach the handler as Symfony's argument resolution passes
 * them: by name, coerced to the declared scalar type, and a value that cannot
 * be coerced is a 404.
 *
 * @internal
 */
#[CoversClass(HttpKernel::class)]
#[CoversClass(RouteParameterResolver::class)]
#[CoversClass(MethodParameterResolver::class)]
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
    public function aClosureCanReceiveTheRequestAndAService(): void
    {
        $routes = new RouteCollection();
        $routes->add('echo', new Route('/echo/{id}', [
            '_controller' => static fn (Request $request, KernelRouteArgumentService $service, int $id): JsonResponse => new JsonResponse([
                'route' => $request->attributes->get('_route'),
                'service' => $service->name,
                'id' => $id,
            ]),
        ]));

        $response = $this->kernel($routes)->handle(new ServerRequest('GET', '/echo/3'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"route":"echo","service":"probe-service","id":3}', (string) $response->getBody());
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
        $routes->add('user_show', new Route('/users/{id}', ['_controller' => ['probe', 'show']]));

        return $routes;
    }

    private function kernel(RouteCollection $routes): HttpKernel
    {
        $psr17 = new Psr17Factory();

        return new HttpKernel(
            $this->container(),
            $routes,
            new RequestContext(),
            new HttpFoundationFactory(),
            new PsrHttpFactory($psr17, $psr17, $psr17, $psr17),
            false,
        );
    }

    private function container(): ContainerInterface
    {
        $probe = new class {
            public function show(int $id): JsonResponse
            {
                return new JsonResponse(['id' => $id]);
            }
        };

        $services = ['probe' => $probe, KernelRouteArgumentService::class => new KernelRouteArgumentService('probe-service')];

        return new readonly class($services) implements ContainerInterface {
            /**
             * @param array<string, object> $services
             */
            public function __construct(private array $services) {}

            public function get(string $id): mixed
            {
                return $this->services[$id] ?? throw new RuntimeException('Unbound service: ' . $id);
            }

            public function has(string $id): bool
            {
                return isset($this->services[$id]);
            }
        };
    }
}

final readonly class KernelRouteArgumentService
{
    public function __construct(public string $name) {}
}
