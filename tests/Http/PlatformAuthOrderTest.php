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

use Middag\Framework\Http\Contract\ControllerInterface;
use Middag\Framework\Http\HttpKernel;
use Middag\Framework\Tests\Http\Fixture\PlatformAuthController;
use Middag\Framework\Tests\Http\Fixture\PlatformCheckOptOut;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionMethod;
use RuntimeException;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The platform hook (applyPlatformAuth) runs for every dispatched route after
 * the generic #[Auth] flags, a public route included, so a platform attribute
 * on a public action reaches the controller.
 *
 * @internal
 */
#[CoversClass(HttpKernel::class)]
final class PlatformAuthOrderTest extends TestCase
{
    #[Test]
    public function platformAttributeReachesAPublicRoute(): void
    {
        $body = $this->dispatch('publicOptOut');

        $this->assertSame(['platformCheck' => false, 'publicRoute' => true], $body);
    }

    #[Test]
    public function platformAttributeReachesALoginRequiredRoute(): void
    {
        $body = $this->dispatch('protectedOptOut');

        $this->assertSame(['platformCheck' => false, 'publicRoute' => false], $body);
    }

    #[Test]
    public function platformAttributeReachesARouteWithoutAuth(): void
    {
        $body = $this->dispatch('undeclaredOptOut');

        $this->assertSame(['platformCheck' => false, 'publicRoute' => false], $body);
    }

    #[Test]
    public function publicRouteWithoutPlatformAttributeKeepsThePlatformCheck(): void
    {
        $body = $this->dispatch('publicDefault');

        $this->assertSame(['platformCheck' => true, 'publicRoute' => true], $body);
    }

    /**
     * @return array<string, mixed>
     */
    private function dispatch(string $action): array
    {
        $routes = new RouteCollection();
        $routes->add($action, new Route('/' . $action, ['_controller' => [PlatformAuthController::class, $action]]));

        $psr17 = new Psr17Factory();
        $kernel = new class($this->container(), $routes, new RequestContext(), new HttpFoundationFactory(), new PsrHttpFactory($psr17, $psr17, $psr17, $psr17)) extends HttpKernel {
            protected function applyPlatformAuth(ControllerInterface $controller, string $method): void
            {
                $attributes = (new ReflectionMethod($controller, $method))->getAttributes(PlatformCheckOptOut::class);

                if ($attributes !== [] && $controller instanceof PlatformAuthController) {
                    $controller->relaxPlatformCheck();
                }
            }
        };

        $response = $kernel->handle((new ServerRequest('GET', '/' . $action))->withHeader('Accept', 'application/json'));

        $this->assertSame(200, $response->getStatusCode());

        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function container(): ContainerInterface
    {
        return new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                if ($id === PlatformAuthController::class) {
                    return new PlatformAuthController();
                }

                throw new RuntimeException('Unbound service: ' . $id);
            }

            public function has(string $id): bool
            {
                return $id === PlatformAuthController::class;
            }
        };
    }
}
