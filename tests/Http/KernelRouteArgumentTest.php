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

        return new readonly class($probe) implements ContainerInterface {
            public function __construct(private object $probe) {}

            public function get(string $id): mixed
            {
                return 'probe' === $id ? $this->probe : throw new RuntimeException('Unbound service: ' . $id);
            }

            public function has(string $id): bool
            {
                return 'probe' === $id;
            }
        };
    }
}
