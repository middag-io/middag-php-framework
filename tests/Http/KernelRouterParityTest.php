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

use Middag\Framework\Http\Routing\RedirectingUrlMatcher;
use Middag\Framework\Http\Routing\RouteMiddlewareStack;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Route matching follows Symfony's RouterListener and RedirectableUrlMatcher:
 * request attributes, the request context, and trailing-slash and scheme
 * redirects.
 *
 * @internal
 */
#[CoversClass(RedirectingUrlMatcher::class)]
final class KernelRouterParityTest extends TestCase
{
    #[Test]
    public function matchedRouteSetsRouteControllerAndRouteParamsAttributes(): void
    {
        $routes = new RouteCollection();
        $routes->add('ticket_show', new Route('/tickets/{id}', [
            '_controller' => [KernelRouterProbe::class, 'show'],
            RouteMiddlewareStack::MIDDLEWARE_DEFAULT => [],
            'tab' => 'details',
        ]));

        $response = $this->kernel($routes)->handle(new ServerRequest('GET', '/tickets/42'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            '_controller' => [KernelRouterProbe::class, 'show'],
            '_route' => 'ticket_show',
            '_route_params' => ['tab' => 'details', 'id' => '42'],
            'id' => '42',
            'tab' => 'details',
        ], $this->json($response));
    }

    #[Test]
    public function requestContextKeepsPortAndQueryString(): void
    {
        $context = new RequestContext();
        $routes = new RouteCollection();
        $routes->add('home', new Route('/home', ['_controller' => static fn (): JsonResponse => new JsonResponse([])]));

        $this->kernel($routes, $context)->handle(new ServerRequest('GET', 'http://example.test:8080/home?page=2'));

        self::assertSame('example.test', $context->getHost());
        self::assertSame(8080, $context->getHttpPort());
        self::assertSame('page=2', $context->getQueryString());
        self::assertSame('/home', $context->getPathInfo());
        self::assertSame(
            'http://example.test:8080/home',
            (new UrlGenerator($routes, $context))->generate('home', [], UrlGeneratorInterface::ABSOLUTE_URL),
        );
    }

    #[Test]
    public function hostBasePathOverridesOnlyTheBaseUrl(): void
    {
        $context = new RequestContext();
        $routes = new RouteCollection();
        $routes->add('home', new Route('/home', ['_controller' => static fn (): JsonResponse => new JsonResponse([])]));

        $this->kernel($routes, $context)->handle($this->request('GET', 'https://example.test:8443/local/app/index.php/home?x=1', '/local/app/index.php'));

        self::assertSame('/local/app/index.php', $context->getBaseUrl());
        self::assertSame(8443, $context->getHttpsPort());
        self::assertSame('x=1', $context->getQueryString());
    }

    #[Test]
    public function trailingSlashRedirectsToTheRouteKeepingHostPortAndQuery(): void
    {
        $routes = new RouteCollection();
        $routes->add('tickets', new Route('/tickets', ['_controller' => static fn (): JsonResponse => new JsonResponse([])]));

        $response = $this->kernel($routes)->handle(new ServerRequest('GET', 'http://example.test:8080/tickets/?page=2'));

        self::assertSame(301, $response->getStatusCode());
        self::assertSame('http://example.test:8080/tickets?page=2', $response->getHeaderLine('Location'));
    }

    /**
     * Symfony's `RedirectableUrlMatcher` decides that a GET with a trailing slash
     * deserves a redirect; the kernel answers it with the status FrameworkBundle's
     * redirect controller gives a `permanent: true` redirect, a 301. The status
     * is the matcher's one constant, not a number repeated in the kernel.
     */
    #[Test]
    public function theTrailingSlashRedirectStatusIsTheMatcherPermanentRedirect(): void
    {
        $routes = new RouteCollection();
        $routes->add('tickets', new Route('/tickets', ['_controller' => static fn (): JsonResponse => new JsonResponse([])]));

        $matched = (new RedirectingUrlMatcher($routes, new RequestContext()))->matchRequest(Request::create('/tickets/'));
        self::assertArrayHasKey(RedirectingUrlMatcher::REDIRECT_URL, $matched);
        self::assertArrayNotHasKey('_middleware', $matched);

        self::assertSame(301, RedirectingUrlMatcher::REDIRECT_STATUS);
        self::assertSame(
            RedirectingUrlMatcher::REDIRECT_STATUS,
            $this->kernel($routes)->handle(new ServerRequest('GET', 'http://example.test/tickets/'))->getStatusCode(),
        );
    }

    #[Test]
    public function missingTrailingSlashRedirectsToTheRoute(): void
    {
        $routes = new RouteCollection();
        $routes->add('tickets', new Route('/tickets/', ['_controller' => static fn (): JsonResponse => new JsonResponse([])]));

        $response = $this->kernel($routes)->handle(new ServerRequest('HEAD', 'https://example.test/tickets'));

        self::assertSame(301, $response->getStatusCode());
        self::assertSame('https://example.test/tickets/', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function trailingSlashRedirectHonoursTheHostBasePath(): void
    {
        $routes = new RouteCollection();
        $routes->add('tickets', new Route('/tickets', ['_controller' => static fn (): JsonResponse => new JsonResponse([])]));

        $response = $this->kernel($routes)
            ->handle($this->request('GET', 'https://example.test/local/app/index.php/tickets/', '/local/app/index.php'));

        self::assertSame(301, $response->getStatusCode());
        self::assertSame('https://example.test/local/app/index.php/tickets', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function trailingSlashOnAnUnsafeMethodIsNotRedirected(): void
    {
        $routes = new RouteCollection();
        $routes->add('tickets', (new Route('/tickets', ['_controller' => static fn (): JsonResponse => new JsonResponse([])]))->setMethods(['GET', 'POST']));

        $response = $this->kernel($routes)->handle(new ServerRequest('POST', 'http://example.test/tickets/'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function redirectStaysOnTheRequestHost(): void
    {
        $routes = new RouteCollection();
        $routes->add('any', new Route('/{path}', ['_controller' => static fn (): JsonResponse => new JsonResponse([])], ['path' => '.+[^/]']));

        $response = $this->kernel($routes)->handle(new ServerRequest('GET', 'http://example.test//evil.test/'));

        self::assertSame(301, $response->getStatusCode());
        self::assertStringStartsWith('http://example.test/', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function routeRequiringHttpsRedirectsAnHttpRequest(): void
    {
        $routes = new RouteCollection();
        $routes->add('secure', (new Route('/secure', ['_controller' => static fn (): JsonResponse => new JsonResponse([])]))->setSchemes(['https']));

        $response = $this->kernel($routes)->handle(new ServerRequest('GET', 'http://example.test/secure?a=b'));

        self::assertSame(301, $response->getStatusCode());
        self::assertSame('https://example.test/secure?a=b', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function routeRequiringHttpsIsNotServedOverHttpForAnUnsafeMethod(): void
    {
        $routes = new RouteCollection();
        $routes->add('secure', (new Route('/secure', ['_controller' => static fn (): JsonResponse => new JsonResponse([])]))->setSchemes(['https'])->setMethods(['POST']));

        $response = $this->kernel($routes)->handle(new ServerRequest('POST', 'http://example.test/secure'));

        self::assertSame(404, $response->getStatusCode());
    }

    private function kernel(RouteCollection $routes, RequestContext $context = new RequestContext()): KernelHarness
    {
        return KernelHarness::create($routes, $context)->controller(KernelRouterProbe::class);
    }

    /**
     * The front controller of the host: its script name is the base path.
     */
    private function request(string $method, string $uri, ?string $scriptName = null): ServerRequest
    {
        $server = $scriptName === null ? [] : ['SCRIPT_NAME' => $scriptName, 'SCRIPT_FILENAME' => '/var/www/html' . $scriptName, 'PHP_SELF' => $scriptName];

        return new ServerRequest($method, $uri, [], null, '1.1', $server);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        // @var array<string, mixed> $decoded
        return $decoded;
    }
}

/**
 * @internal
 */
final class KernelRouterProbe
{
    public function show(Request $request): JsonResponse
    {
        $attributes = $request->attributes->all();
        // Symfony 8.x adds this one after the router; it is not the router's.
        unset($attributes['_controller_attributes']);
        ksort($attributes);

        return new JsonResponse($attributes);
    }
}
