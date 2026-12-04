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
use Middag\Framework\Tests\Http\Fixture\RoutingParity\AccountController;
use Middag\Framework\Tests\Http\Fixture\RoutingParity\CatalogController;
use Middag\Framework\Tests\Http\Fixture\RoutingParity\StatusController;
use Middag\Framework\Tests\Http\Support\Host\HostKernel;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

/**
 * Regression suite for attribute routing end to end: a route table built from
 * several controllers by the RouteLoader, served through the HTTP kernel, and
 * read by the three kinds of `_controller` consumers (the kernel itself, a
 * host page that matches and calls `[class, method]`, and a host REST
 * registrar that walks the RouteCollection and destructures `_controller`).
 *
 * Where Symfony decides the outcome (Allow header, route order), the expected
 * value is also asked of Symfony's own UrlMatcher on the same collection.
 *
 * @internal
 */
#[CoversClass(HttpKernelFactory::class)]
#[CoversClass(RouteLoader::class)]
#[CoversClass(AttributeRouteControllerLoader::class)]
#[CoversClass(RedirectingUrlMatcher::class)]
final class KernelRoutingRegressionTest extends TestCase
{
    #[Test]
    public function theRouteTableIsTheOneSymfonysAttributeLoaderBuilds(): void
    {
        $export = 'catalog.' . strtolower(str_replace('\\', '_', CatalogController::class)) . '_export';

        $table = [];
        foreach ($this->routes()->all() as $name => $route) {
            $table[$name] = [
                $route->getPath(),
                implode('|', $route->getMethods()),
                $route->getHost(),
                implode('|', $route->getSchemes()),
                $route->getDefault('_controller'),
            ];
        }

        self::assertSame([
            // Priority 1 sorts ahead of every priority-0 route.
            'catalog.latest' => ['/catalog/latest', 'GET', '', '', [CatalogController::class, 'latest']],
            'catalog.index' => ['/catalog', 'GET', '', '', [CatalogController::class, 'index']],
            'catalog.items.create' => ['/catalog/items', 'POST', '', '', [CatalogController::class, 'create']],
            'catalog.items.show' => ['/catalog/items/{id}', 'GET', '', '', [CatalogController::class, 'show']],
            'catalog.items.update' => ['/catalog/items/{id}', 'PUT|PATCH', '', '', [CatalogController::class, 'update']],
            'catalog.items.delete' => ['/catalog/items/{id}', 'DELETE', '', '', [CatalogController::class, 'delete']],
            'catalog.search' => ['/catalog/search', 'GET', '', '', [CatalogController::class, 'search']],
            $export => ['/catalog/export', 'GET', '', '', [CatalogController::class, 'export']],
            $export . '_1' => ['/catalog/export.csv', 'GET', '', '', [CatalogController::class, 'export']],
            'catalog.browse' => ['/catalog/browse/{page}', 'GET', '', '', [CatalogController::class, 'browse']],
            'catalog.page' => ['/catalog/{slug}', 'GET', '', '', [CatalogController::class, 'page']],
            'account.profile' => ['/account/profile', 'GET', 'account.example.test', 'https', [AccountController::class, 'profile']],
            'status' => ['/status', 'GET', '', '', [StatusController::class, '__invoke']],
        ], $table);
        self::assertSame(1, $this->routes()->get('catalog.browse')?->getDefault('page'));
    }

    #[Test]
    public function anUnknownPathOrAFailedRequirementAnswers404(): void
    {
        self::assertSame(404, $this->handle('GET', 'http://example.test/nowhere')->getStatusCode());
        self::assertSame(404, $this->handle('GET', 'http://example.test/catalog/items/abc')->getStatusCode());
        self::assertSame(404, $this->handle('GET', 'http://example.test/catalog/browse/next')->getStatusCode());
    }

    #[Test]
    public function aKnownPathWithAnotherMethodAnswers405WithSymfonysAllow(): void
    {
        $response = $this->handle('POST', 'http://example.test/catalog/items/7');

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET, PUT, PATCH, DELETE', $response->getHeaderLine('Allow'));
        self::assertSame($this->symfonyAllow('POST', '/catalog/items/7'), $response->getHeaderLine('Allow'));

        // The catch-all `/catalog/{slug}` also matches `/catalog/items`, so its
        // GET joins the Allow list, as in Symfony.
        $create = $this->handle('PUT', 'http://example.test/catalog/items');
        self::assertSame(405, $create->getStatusCode());
        self::assertSame('POST, GET', $create->getHeaderLine('Allow'));
        self::assertSame($this->symfonyAllow('PUT', '/catalog/items'), $create->getHeaderLine('Allow'));
    }

    #[Test]
    public function eachMethodOnASharedPathReachesItsAction(): void
    {
        self::assertSame(['action' => 'show', 'id' => '7'], $this->json($this->handle('GET', 'http://example.test/catalog/items/7')));
        self::assertSame(['action' => 'update', 'id' => '7'], $this->json($this->handle('PUT', 'http://example.test/catalog/items/7')));
        self::assertSame(['action' => 'update', 'id' => '7'], $this->json($this->handle('PATCH', 'http://example.test/catalog/items/7')));
        self::assertSame(['action' => 'delete', 'id' => '7'], $this->json($this->handle('DELETE', 'http://example.test/catalog/items/7')));
        self::assertSame(['action' => 'create'], $this->json($this->handle('POST', 'http://example.test/catalog/items')));
    }

    #[Test]
    public function headOnAGetRouteAnswersWithoutABody(): void
    {
        $response = $this->handle('HEAD', 'http://example.test/catalog/items/7');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('', (string) $response->getBody());
    }

    #[Test]
    public function aTrailingSlashRedirectsKeepingTheNonDefaultPortAndTheQuery(): void
    {
        $search = $this->handle('GET', 'http://example.test:8080/catalog/search/?q=lamp&page=2');
        self::assertSame(301, $search->getStatusCode());
        self::assertSame('http://example.test:8080/catalog/search?q=lamp&page=2', $search->getHeaderLine('Location'));

        $index = $this->handle('HEAD', 'https://example.test:8443/catalog/?sort=name');
        self::assertSame(301, $index->getStatusCode());
        self::assertSame('https://example.test:8443/catalog?sort=name', $index->getHeaderLine('Location'));

        $defaultPort = $this->handle('GET', 'http://example.test:80/catalog/search/');
        self::assertSame('http://example.test/catalog/search', $defaultPort->getHeaderLine('Location'));

        self::assertSame(404, $this->handle('POST', 'http://example.test/catalog/items/')->getStatusCode());
    }

    #[Test]
    public function theClassLevelHostSchemesAndMethodsApplyToTheAction(): void
    {
        self::assertSame(['action' => 'profile'], $this->json($this->handle('GET', 'https://account.example.test/account/profile')));
        self::assertSame(404, $this->handle('GET', 'https://other.example.test/account/profile')->getStatusCode());

        $plain = $this->handle('GET', 'http://account.example.test/account/profile?tab=keys');
        self::assertSame(301, $plain->getStatusCode());
        self::assertSame('https://account.example.test/account/profile?tab=keys', $plain->getHeaderLine('Location'));

        $post = $this->handle('POST', 'https://account.example.test/account/profile');
        self::assertSame(405, $post->getStatusCode());
        self::assertSame('GET', $post->getHeaderLine('Allow'));
    }

    #[Test]
    public function priorityOvertakesAnEarlierCatchAll(): void
    {
        self::assertSame(['action' => 'latest'], $this->json($this->handle('GET', 'http://example.test/catalog/latest')));
        self::assertSame(['action' => 'page', 'slug' => 'garden'], $this->json($this->handle('GET', 'http://example.test/catalog/garden')));
    }

    #[Test]
    public function aSignatureDefaultMakesThePlaceholderOptional(): void
    {
        self::assertSame(['action' => 'browse', 'page' => 1], $this->json($this->handle('GET', 'http://example.test/catalog/browse')));
        self::assertSame(['action' => 'browse', 'page' => 4], $this->json($this->handle('GET', 'http://example.test/catalog/browse/4')));
    }

    #[Test]
    public function theEmptyPathUnderAClassPrefixAndAnInvokableClassAreServed(): void
    {
        self::assertSame(['action' => 'index'], $this->json($this->handle('GET', 'http://example.test/catalog')));
        self::assertSame(['action' => 'status'], $this->json($this->handle('GET', 'http://example.test/status')));
    }

    #[Test]
    public function unnamedRoutesAreServedUnderTheirGeneratedNames(): void
    {
        self::assertSame(['action' => 'export'], $this->json($this->handle('GET', 'http://example.test/catalog/export')));
        self::assertSame(['action' => 'export'], $this->json($this->handle('GET', 'http://example.test/catalog/export.csv')));
    }

    #[Test]
    public function aliasesAndGeneratedNamesGenerateTheRouteUrl(): void
    {
        $generator = new UrlGenerator($this->routes(), new RequestContext());
        $export = 'catalog.' . strtolower(str_replace('\\', '_', CatalogController::class)) . '_export';

        self::assertSame('/catalog/search', $generator->generate('catalog.find'));
        self::assertSame($generator->generate('catalog.search', ['q' => 'lamp']), $generator->generate('catalog.find', ['q' => 'lamp']));
        self::assertSame('/catalog/export', $generator->generate($export));
        self::assertSame('/catalog/export.csv', $generator->generate($export . '_1'));
        self::assertSame('/catalog/browse', $generator->generate('catalog.browse'));
        self::assertSame('/catalog/browse/3', $generator->generate('catalog.browse', ['page' => 3]));
        self::assertSame('/catalog', $generator->generate('catalog.index'));
    }

    #[Test]
    public function everyControllerConsumerReadsTheSameClassAndMethod(): void
    {
        $container = new ContainerBuilder();
        $routes = $this->routes($container);
        $host = HostKernel::build($routes, $this->controllers(), container: $container);
        $container = $host->container;

        // 1. The kernel dispatches the request.
        $kernel = $host->handle(new ServerRequest('GET', 'http://example.test/catalog/items/7'));
        self::assertSame(['action' => 'show', 'id' => '7'], $this->json($kernel));

        // 2. A host page matches the path itself and calls [class, method] on
        //    the controller the container holds.
        $parameters = (new UrlMatcher($routes, new RequestContext()))->match('/catalog/items/7');
        self::assertSame([CatalogController::class, 'show'], $parameters['_controller']);
        [$class, $method] = $parameters['_controller'];
        $controller = $container->get($class);
        self::assertInstanceOf(CatalogController::class, $controller);
        $page = $controller->{$method}($parameters['id']);
        self::assertInstanceOf(JsonResponse::class, $page);
        self::assertSame((string) $kernel->getBody(), $page->getContent());

        // 3. A host REST registrar walks the collection and destructures
        //    _controller into a callable for each route, without matching.
        $registered = [];
        foreach ($routes as $name => $route) {
            [$class, $method] = $route->getDefault('_controller');
            self::assertTrue(method_exists($class, $method), $name);
            $registered[$route->getPath()][implode('|', $route->getMethods())] = $class . '::' . $method;
        }

        self::assertSame(CatalogController::class . '::show', $registered['/catalog/items/{id}']['GET']);
        self::assertSame(CatalogController::class . '::update', $registered['/catalog/items/{id}']['PUT|PATCH']);
        self::assertSame(CatalogController::class . '::delete', $registered['/catalog/items/{id}']['DELETE']);
        self::assertSame(StatusController::class . '::__invoke', $registered['/status']['GET']);
        self::assertSame(AccountController::class . '::profile', $registered['/account/profile']['GET']);
    }

    private function routes(?ContainerBuilder $container = null): RouteCollection
    {
        $routes = new RouteCollection();
        $controllers = [CatalogController::class, AccountController::class, StatusController::class];
        $container ??= new ContainerBuilder();
        $loader = new RouteLoader();

        foreach ($controllers as $controller) {
            if (!$container->has($controller)) {
                $container->register($controller)->setAutowired(true)->setAutoconfigured(true)->setPublic(true);
            }

            $loader->loadRoutes($routes, $container, $controller);
        }

        return $routes;
    }

    private function handle(string $method, string $uri): ResponseInterface
    {
        $container = new ContainerBuilder();
        $routes = $this->routes($container);

        return HostKernel::build($routes, $this->controllers(), container: $container)->handle(new ServerRequest($method, $uri));
    }

    /**
     * @return list<class-string>
     */
    private function controllers(): array
    {
        return [CatalogController::class, AccountController::class, StatusController::class];
    }

    /**
     * The Allow list Symfony's own matcher reports for the request.
     */
    private function symfonyAllow(string $method, string $path): string
    {
        try {
            (new UrlMatcher($this->routes(), new RequestContext('', $method)))->match($path);
        } catch (MethodNotAllowedException $methodNotAllowedException) {
            return implode(', ', $methodNotAllowedException->getAllowedMethods());
        }

        self::fail('Symfony matched ' . $method . ' ' . $path);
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
