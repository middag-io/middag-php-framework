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
use Middag\Framework\Http\Routing\AttributeRouteControllerLoader;
use Middag\Framework\Http\Routing\RouteLoader;
use Middag\Framework\Tests\Http\Fixture\AttributeRouting\DevToolsController;
use Middag\Framework\Tests\Http\Fixture\AttributeRouting\EnvironmentRoutesController;
use Middag\Framework\Tests\Http\Fixture\AttributeRouting\GroupedController;
use Middag\Framework\Tests\Http\Fixture\AttributeRouting\InvokableController;
use Middag\Framework\Tests\Http\Fixture\AttributeRouting\RouteArgumentsController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

/**
 * Routes loaded from #[Route] attributes match through the kernel as Symfony
 * matches them: methods, requirements, host, schemes, priority, localized
 * paths, optional placeholders, class-level routes and invokable controllers.
 *
 * @internal
 */
#[CoversClass(HttpKernel::class)]
#[CoversClass(RouteLoader::class)]
#[CoversClass(AttributeRouteControllerLoader::class)]
final class KernelAttributeRoutingTest extends TestCase
{
    #[Test]
    public function aMethodRestrictedRouteAnswers405WithAllow(): void
    {
        $response = $this->handle('GET', 'http://example.test/items');

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('POST', $response->getHeaderLine('Allow'));
        self::assertSame(['action' => 'create'], $this->json($this->handle('POST', 'http://example.test/items')));
    }

    #[Test]
    public function requirementsAndDefaultsApply(): void
    {
        self::assertSame(
            ['action' => 'show', 'id' => '42', 'tab' => 'info'],
            $this->json($this->handle('GET', 'http://example.test/items/42')),
        );
        self::assertSame(404, $this->handle('GET', 'http://example.test/items/abc')->getStatusCode());
    }

    #[Test]
    public function aHostRestrictedRouteMatchesOnlyItsHost(): void
    {
        self::assertSame(['action' => 'hosted'], $this->json($this->handle('GET', 'http://api.example.test/hosted')));
        self::assertSame(404, $this->handle('GET', 'http://other.example.test/hosted')->getStatusCode());
    }

    #[Test]
    public function anHttpsOnlyRouteRedirectsPlainHttp(): void
    {
        $response = $this->handle('GET', 'http://example.test/secure');

        self::assertSame(301, $response->getStatusCode());
        self::assertSame('https://example.test/secure', $response->getHeaderLine('Location'));
        self::assertSame(['action' => 'secure'], $this->json($this->handle('GET', 'https://example.test/secure')));
    }

    #[Test]
    public function aUtf8PathMatches(): void
    {
        self::assertSame(['action' => 'cafe'], $this->json($this->handle('GET', 'http://example.test/caf%C3%A9')));
    }

    #[Test]
    public function aParameterDefaultMakesThePlaceholderOptional(): void
    {
        self::assertSame(['action' => 'pages', 'page' => 1], $this->json($this->handle('GET', 'http://example.test/pages')));
        self::assertSame(['action' => 'pages', 'page' => 3], $this->json($this->handle('GET', 'http://example.test/pages/3')));
    }

    #[Test]
    public function eachRepeatedRouteReachesTheAction(): void
    {
        self::assertSame(['action' => 'repeated'], $this->json($this->handle('GET', 'http://example.test/first')));
        self::assertSame(['action' => 'repeated'], $this->json($this->handle('GET', 'http://example.test/second')));
    }

    #[Test]
    public function priorityDecidesBetweenOverlappingRoutes(): void
    {
        self::assertSame(['action' => 'blog.latest'], $this->json($this->handle('GET', 'http://example.test/blog/latest')));
        self::assertSame(
            ['action' => 'blog.show', 'slug' => 'hello'],
            $this->json($this->handle('GET', 'http://example.test/blog/hello')),
        );
    }

    #[Test]
    public function eachLocalizedPathMatchesWithItsLocale(): void
    {
        self::assertSame(['action' => 'about', 'locale' => 'en'], $this->json($this->handle('GET', 'http://example.test/about')));
        self::assertSame(['action' => 'about', 'locale' => 'fr'], $this->json($this->handle('GET', 'http://example.test/a-propos')));
    }

    #[Test]
    public function aRouteBoundToAnEnvironmentIsNotServed(): void
    {
        self::assertSame(404, $this->handle('GET', 'http://example.test/dev-only')->getStatusCode());
        self::assertSame(404, $this->handle('GET', 'http://example.test/env/dev')->getStatusCode());
        self::assertSame(404, $this->handle('GET', 'http://example.test/dev-tools/status')->getStatusCode());
        self::assertSame(['action' => 'env.any'], $this->json($this->handle('GET', 'http://example.test/env/any')));
    }

    #[Test]
    public function theDevEnvServesDevRoutesAndNotProdOnes(): void
    {
        self::assertSame(['action' => 'dev_only'], $this->json($this->handle('GET', 'http://example.test/dev-only', 'dev')));
        self::assertSame(['action' => 'env.dev'], $this->json($this->handle('GET', 'http://example.test/env/dev', 'dev')));
        self::assertSame(['action' => 'env.dev_or_test'], $this->json($this->handle('GET', 'http://example.test/env/dev-or-test', 'dev')));
        self::assertSame(['action' => 'env.any'], $this->json($this->handle('GET', 'http://example.test/env/any', 'dev')));
        self::assertSame(404, $this->handle('GET', 'http://example.test/env/prod', 'dev')->getStatusCode());
    }

    #[Test]
    public function aClassLevelEnvGatesEveryRouteOfTheClass(): void
    {
        self::assertSame(['action' => 'dev_tools.status'], $this->json($this->handle('GET', 'http://example.test/dev-tools/status', 'dev')));
        self::assertSame(404, $this->handle('GET', 'http://example.test/dev-tools/status', 'prod')->getStatusCode());
        self::assertSame(['action' => 'env.prod'], $this->json($this->handle('GET', 'http://example.test/env/prod', 'prod')));
    }

    #[Test]
    public function theClassLevelRouteRestrictsMethodsAndJoinsTheEmptyPath(): void
    {
        self::assertSame(['action' => 'index'], $this->json($this->handle('GET', 'http://example.test/api')));
        self::assertSame(301, $this->handle('GET', 'http://example.test/api/')->getStatusCode());
        self::assertSame(405, $this->handle('POST', 'http://example.test/api')->getStatusCode());
        self::assertSame(404, $this->handle('GET', 'http://example.test/api/items/abc')->getStatusCode());
        self::assertSame(['action' => 'item', 'id' => '7'], $this->json($this->handle('GET', 'http://example.test/api/items/7')));
    }

    #[Test]
    public function anInvokableClassRouteDispatchesToInvoke(): void
    {
        self::assertSame(['action' => 'invoke'], $this->json($this->handle('GET', 'http://example.test/invoke')));
    }

    private function handle(string $method, string $uri, ?string $env = null): ResponseInterface
    {
        $routes = new RouteCollection();
        $container = new ContainerBuilder();
        $loader = new RouteLoader($env);

        $controllers = [
            RouteArgumentsController::class,
            GroupedController::class,
            InvokableController::class,
            EnvironmentRoutesController::class,
            DevToolsController::class,
        ];

        foreach ($controllers as $controller) {
            $loader->loadRoutes($routes, $container, $controller);
        }

        $container->compile();
        $psr17 = new Psr17Factory();

        $kernel = new HttpKernel(
            $container,
            $routes,
            new RequestContext(),
            new HttpFoundationFactory(),
            new PsrHttpFactory($psr17, $psr17, $psr17, $psr17),
            false,
        );

        return $kernel->handle(new ServerRequest($method, $uri));
    }

    /**
     * @return array<mixed>
     */
    private function json(ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $decoded = json_decode((string) $response->getBody(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
