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
use Middag\Framework\Http\Routing\RouteLoader;
use Middag\Framework\Tests\Http\Fixture\RouteSource\PingController;
use Middag\Framework\Tests\Http\Fixture\RouteSource\WarmUpRouteLoader;
use Middag\Framework\Tests\Http\Fixture\RoutingParity\AccountController;
use Middag\Framework\Tests\Http\Fixture\RoutingParity\CatalogController;
use Middag\Framework\Tests\Http\Fixture\RoutingParity\StatusController;
use Middag\Framework\Tests\Http\Support\Host\HostKernel;
use Middag\Framework\Tests\Http\Support\Routing\CompiledRedirectingUrlMatcher;
use Middag\Framework\Tests\Http\Support\Routing\SyntheticUrlMatcherPass;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

/**
 * The route-source contract of 2.0.0 (middag-io/middag-php-framework#281):
 * routes are born at warm-up, and a matcher compiled from that collection is
 * allowed to replace the rebuilt one in a 2.x MINOR.
 *
 * Two claims, both held to the same regression cases as
 * {@see KernelRoutingRegressionTest}:
 *
 * 1. a route that exists only because a `RouteLoaderInterface` was asked for
 *    it while the router was being built is matched and served;
 * 2. the kernel answers identically with the matcher it rebuilds today and
 *    with one compiled by Symfony's `CompiledUrlMatcherDumper` from the same
 *    warm-up collection, redirects and `Allow` lists included. So a MINOR may
 *    cache the matcher without that being a break.
 *
 * What is deliberately not tested here: that a route written into the live
 * `RouteCollection` after the router is built stops matching. Today it still
 * matches, because the matcher is rebuilt per request. 2.0.0 declares that
 * unsupported without preventing it; making it fail belongs with the fix of
 * the consumer that relies on it (middag-io/middag-php-core#544).
 *
 * @internal
 */
final class KernelRouteSourceContractTest extends TestCase
{
    /**
     * The regression cases of {@see KernelRoutingRegressionTest}, as requests.
     *
     * @return list<array{string, string}>
     */
    public static function regressionCases(): array
    {
        return [
            ['GET', 'http://example.test/catalog'],
            ['GET', 'http://example.test/catalog/latest'],
            ['GET', 'http://example.test/catalog/garden'],
            ['GET', 'http://example.test/catalog/browse'],
            ['GET', 'http://example.test/catalog/browse/4'],
            ['GET', 'http://example.test/catalog/browse/next'],
            ['GET', 'http://example.test/catalog/export'],
            ['GET', 'http://example.test/catalog/export.csv'],
            ['GET', 'http://example.test/catalog/items/7'],
            ['PUT', 'http://example.test/catalog/items/7'],
            ['PATCH', 'http://example.test/catalog/items/7'],
            ['DELETE', 'http://example.test/catalog/items/7'],
            ['POST', 'http://example.test/catalog/items/7'],
            ['POST', 'http://example.test/catalog/items'],
            ['PUT', 'http://example.test/catalog/items'],
            ['GET', 'http://example.test/catalog/items/abc'],
            ['HEAD', 'http://example.test/catalog/items/7'],
            ['GET', 'http://example.test/status'],
            ['GET', 'http://example.test/nowhere'],
            // Trailing slash, scheme and port: the redirect cases.
            ['GET', 'http://example.test:8080/catalog/search/?q=lamp&page=2'],
            ['HEAD', 'https://example.test:8443/catalog/?sort=name'],
            ['GET', 'http://example.test:80/catalog/search/'],
            ['POST', 'http://example.test/catalog/items/'],
            ['GET', 'https://account.example.test/account/profile'],
            ['GET', 'https://other.example.test/account/profile'],
            ['GET', 'http://account.example.test/account/profile?tab=keys'],
            ['POST', 'https://account.example.test/account/profile'],
            // The route that exists only because a route source added it.
            ['GET', 'http://example.test/warm-up/ping'],
            ['GET', 'http://example.test/warm-up/ping/lamp'],
            ['GET', 'http://example.test/warm-up/ping/7'],
            ['POST', 'http://example.test/warm-up/ping'],
        ];
    }

    #[Test]
    public function aRouteFromARouteSourceEvaluatedAtWarmUpIsMatchedAndServed(): void
    {
        $routes = $this->routes();

        self::assertNotNull($routes->get(WarmUpRouteLoader::ROUTE_NAME), 'the route source did not reach the collection');

        $response = $this->handle($this->host(), 'GET', 'http://example.test/warm-up/ping/lamp');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['action' => 'ping', 'name' => 'lamp'], $this->json($response));

        // The default of the route source applies, as it would for a #[Route].
        self::assertSame(
            ['action' => 'ping', 'name' => 'world'],
            $this->json($this->handle($this->host(), 'GET', 'http://example.test/warm-up/ping')),
        );
    }

    #[Test]
    public function aCompiledMatcherAnswersEveryRegressionCaseLikeTheRebuiltOne(): void
    {
        $rebuilt = $this->host();
        $compiled = $this->host(compiled: true);

        foreach (self::regressionCases() as [$method, $uri]) {
            $case = $method . ' ' . $uri;

            self::assertSame(
                $this->shape($this->handle($rebuilt, $method, $uri)),
                $this->shape($this->handle($compiled, $method, $uri)),
                'the compiled matcher answered differently for ' . $case,
            );
        }
    }

    #[Test]
    public function theCompiledMatcherIsASnapshotOfTheWarmUpCollectionAndServesItsRoutes(): void
    {
        $compiledRoutes = (new CompiledUrlMatcherDumper($this->routes()))->getCompiledRoutes();

        // The compiled table is the warm-up collection turned into data: the
        // static paths of both route sources are already in it, and nothing
        // reads the collection again afterwards. That is what lets a MINOR
        // dump it once and keep it.
        $static = $compiledRoutes[1];
        self::assertIsArray($static);
        self::assertArrayHasKey('/status', $static);
        self::assertArrayHasKey('/catalog', $static);

        $host = $this->host(compiled: true);

        self::assertSame(
            ['action' => 'ping', 'name' => 'lamp'],
            $this->json($this->handle($host, 'GET', 'http://example.test/warm-up/ping/lamp')),
        );
        self::assertSame(200, $this->handle($host, 'GET', 'http://example.test/status')->getStatusCode());
    }

    /**
     * Status, the headers a route decides, and the body: what the kernel's
     * answer is made of, for two matchers over the same routes.
     *
     * @return array<string, string>
     */
    private function shape(ResponseInterface $response): array
    {
        return [
            'status' => (string) $response->getStatusCode(),
            'allow' => $response->getHeaderLine('Allow'),
            'location' => $response->getHeaderLine('Location'),
            'type' => $response->getHeaderLine('Content-Type'),
            'body' => (string) $response->getBody(),
        ];
    }

    /**
     * The warm-up collection: the attribute routes of the regression fixtures
     * plus the routes of a `RouteLoaderInterface` that is not attribute-based.
     */
    private function routes(?ContainerBuilder $container = null): RouteCollection
    {
        $routes = new RouteCollection();
        $container ??= new ContainerBuilder();
        $loader = new RouteLoader();

        foreach ($this->attributeControllers() as $controller) {
            if (!$container->has($controller)) {
                $container->register($controller)->setAutowired(true)->setAutoconfigured(true)->setPublic(true);
            }

            $loader->loadRoutes($routes, $container, $controller);
        }

        (new WarmUpRouteLoader())->loadRoutes($routes, $container, null);

        return $routes;
    }

    /**
     * A kernel over the warm-up collection. With `compiled`, the matcher the
     * kernel rebuilds per request is replaced by one compiled from that same
     * collection: what a 2.x MINOR is allowed to ship.
     */
    private function host(bool $compiled = false): HostKernel
    {
        $container = new ContainerBuilder();
        $routes = $this->routes($container);

        if (!$compiled) {
            return HostKernel::build($routes, $this->controllers(), container: $container);
        }

        $compiledRoutes = (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();

        $host = HostKernel::build(
            $routes,
            $this->controllers(),
            configure: static function (ContainerBuilder $builder): void {
                // Bound before the kernel's own defaults, which only register
                // what the host has not: the matcher and the listener must
                // share the one context the router listener fills.
                $builder->register(RequestContext::class, RequestContext::class)->setPublic(true);
                $builder->addCompilerPass(new SyntheticUrlMatcherPass());
            },
            container: $container,
        );

        $context = $host->container->get(RequestContext::class);
        self::assertInstanceOf(RequestContext::class, $context);

        $host->container->set(
            HttpKernelFactory::URL_MATCHER_ID,
            new CompiledRedirectingUrlMatcher($compiledRoutes, $context),
        );

        return $host;
    }

    private function handle(HostKernel $host, string $method, string $uri): ResponseInterface
    {
        return $host->handle(new ServerRequest($method, $uri));
    }

    /**
     * @return list<class-string>
     */
    private function attributeControllers(): array
    {
        return [CatalogController::class, AccountController::class, StatusController::class];
    }

    /**
     * @return list<class-string>
     */
    private function controllers(): array
    {
        return [...$this->attributeControllers(), PingController::class];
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
