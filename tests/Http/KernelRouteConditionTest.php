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

use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Routing\AttributeRouteControllerLoader;
use Middag\Framework\Http\Routing\RedirectingUrlMatcher;
use Middag\Framework\Http\Routing\RouteLoader;
use Middag\Framework\Tests\Http\Fixture\AttributeRouting\RouteArgumentsController;
use Middag\Framework\Tests\Http\Fixture\CorsController;
use Middag\Framework\Tests\Http\Routing\Support\ControllerServices;
use Middag\Framework\Tests\Http\Support\ContainerKernel;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Route conditions are evaluated as Symfony evaluates them when it matches
 * the request: the expression sees `request`, `context` and `params`.
 *
 * @internal
 */
#[CoversClass(HttpKernelFactory::class)]
#[CoversClass(RedirectingUrlMatcher::class)]
#[CoversClass(RouteLoader::class)]
#[CoversClass(AttributeRouteControllerLoader::class)]
final class KernelRouteConditionTest extends TestCase
{
    private const string ORIGIN = 'https://app.example';

    #[Test]
    public function anAttributeConditionSeesTheRequestHeaders(): void
    {
        $routes = new RouteCollection();
        $container = ControllerServices::builder(RouteArgumentsController::class);
        (new RouteLoader())->loadRoutes($routes, $container, RouteArgumentsController::class);
        $kernel = ContainerKernel::build($routes, [RouteArgumentsController::class], container: $container);

        $matching = (new ServerRequest('GET', 'http://example.test/conditioned'))->withHeader('X-Probe', 'yes');

        $response = $kernel->handle($matching);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['action' => 'conditioned'], json_decode((string) $response->getBody(), true));
        self::assertSame(404, $kernel->handle(new ServerRequest('GET', 'http://example.test/conditioned'))->getStatusCode());
    }

    #[Test]
    public function aConditionOnARequestHeaderDecidesTheMatch(): void
    {
        $routes = $this->routes('/flagged', "request.headers.get('X-Flag') == '1'");

        self::assertSame(200, $this->handle($routes, (new ServerRequest('GET', '/flagged'))->withHeader('X-Flag', '1'))->getStatusCode());
        self::assertSame(404, $this->handle($routes, (new ServerRequest('GET', '/flagged'))->withHeader('X-Flag', '0'))->getStatusCode());
        self::assertSame(404, $this->handle($routes, new ServerRequest('GET', '/flagged'))->getStatusCode());
    }

    #[Test]
    public function aConditionSeesTheRouteParameters(): void
    {
        $routes = $this->routes('/posts/{id}', 'params["id"] < 100');

        self::assertSame(200, $this->handle($routes, new ServerRequest('GET', '/posts/42'))->getStatusCode());
        self::assertSame(404, $this->handle($routes, new ServerRequest('GET', '/posts/420'))->getStatusCode());
    }

    #[Test]
    public function theContextKeepsTheKernelBasePath(): void
    {
        $routes = $this->routes('/scoped', 'context.getBaseUrl() == "/plugin"');

        self::assertSame(200, $this->handle($routes, $this->underBasePath('http://example.test/scoped', '/plugin'))->getStatusCode());
        self::assertSame(404, $this->handle($routes, new ServerRequest('GET', 'http://example.test/scoped'))->getStatusCode());
    }

    #[Test]
    public function aTrailingSlashRedirectKeepsTheKernelBasePath(): void
    {
        $routes = $this->routes('/items', "request.getMethod() == 'GET'");

        $response = $this->handle($routes, $this->underBasePath('http://example.test/items/?page=2', '/plugin'));

        self::assertSame(301, $response->getStatusCode());
        self::assertSame('http://example.test/plugin/items?page=2', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function aPreflightMatchesAConditionWithTheRequestedMethodAndItsHeaders(): void
    {
        $routes = new RouteCollection();
        $routes->add('open', new Route(
            '/open',
            ['_controller' => [CorsController::class, 'open']],
            methods: ['POST'],
            condition: "request.getMethod() == 'POST' and context.getMethod() == 'POST' and request.headers.has('Origin')",
        ));

        $response = $this->handle($routes, $this->preflight('/open', 'POST'));

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('*', $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function aPreflightTheConditionRejectsIsNotAnswered(): void
    {
        $routes = new RouteCollection();
        $routes->add('open', new Route(
            '/open',
            ['_controller' => [CorsController::class, 'open']],
            methods: ['POST'],
            condition: "request.headers.get('X-Flag') == '1'",
        ));

        $response = $this->handle($routes, $this->preflight('/open', 'POST'));

        self::assertSame(404, $response->getStatusCode());
        self::assertFalse($response->hasHeader('Access-Control-Allow-Methods'));
    }

    #[Test]
    public function aPreflightOverHttpForAnHttpsOnlyRouteIsNotAnswered(): void
    {
        $routes = new RouteCollection();
        $routes->add('secure', new Route(
            '/secure',
            ['_controller' => [CorsController::class, 'open']],
            schemes: ['https'],
            methods: ['GET'],
        ));

        $overHttp = $this->handle($routes, $this->preflight('http://example.test/secure', 'GET'));

        self::assertSame(404, $overHttp->getStatusCode());
        self::assertFalse($overHttp->hasHeader('Access-Control-Allow-Origin'));

        $overHttps = $this->handle($routes, $this->preflight('https://example.test/secure', 'GET'));

        self::assertSame(204, $overHttps->getStatusCode());
        self::assertSame('*', $overHttps->getHeaderLine('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function aPreflightOnANonCanonicalTrailingSlashIsNotAnswered(): void
    {
        $routes = new RouteCollection();
        $routes->add('slash', new Route(
            '/slash',
            ['_controller' => [CorsController::class, 'open']],
            methods: ['GET'],
        ));

        $variant = $this->handle($routes, $this->preflight('http://example.test/slash/', 'GET'));

        self::assertSame(404, $variant->getStatusCode());
        self::assertFalse($variant->hasHeader('Access-Control-Allow-Origin'));

        $canonical = $this->handle($routes, $this->preflight('http://example.test/slash', 'GET'));

        self::assertSame(204, $canonical->getStatusCode());
        self::assertSame('*', $canonical->getHeaderLine('Access-Control-Allow-Origin'));
    }

    private function routes(string $path, string $condition): RouteCollection
    {
        $routes = new RouteCollection();
        $routes->add('conditioned', new Route(
            $path,
            ['_controller' => static fn (): JsonResponse => new JsonResponse(['ok' => true])],
            condition: $condition,
        ));

        return $routes;
    }

    private function preflight(string $path, string $method): ServerRequest
    {
        return (new ServerRequest('OPTIONS', $path))
            ->withHeader('Origin', self::ORIGIN)
            ->withHeader('Access-Control-Request-Method', $method);
    }

    /**
     * The entry point of the host is the script the request was made to: the
     * base path of the context is what the request itself says (`SCRIPT_NAME`),
     * not a kernel option.
     */
    private function underBasePath(string $uri, string $basePath): ServerRequest
    {
        $parts = parse_url($uri);
        $path = $basePath . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');

        return new ServerRequest(
            'GET',
            ($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? 'localhost') . $path,
            serverParams: ['SCRIPT_NAME' => $basePath . '/index.php', 'SCRIPT_FILENAME' => '/srv' . $basePath . '/index.php'],
        );
    }

    private function handle(RouteCollection $routes, ServerRequest $request): ResponseInterface
    {
        return ContainerKernel::build($routes, [CorsController::class])->handle($request);
    }
}
