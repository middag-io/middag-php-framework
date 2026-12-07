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

use InvalidArgumentException;
use LogicException;
use Middag\Framework\Http\Routing\AttributeRouteControllerLoader;
use Middag\Framework\Http\Routing\RouteLoader;
use Middag\Framework\Tests\Http\Fixture\AttributeRouting\DevToolsController;
use Middag\Framework\Tests\Http\Fixture\AttributeRouting\EnvironmentRoutesController;
use Middag\Framework\Tests\Http\Fixture\AttributeRouting\GroupedController;
use Middag\Framework\Tests\Http\Fixture\AttributeRouting\HostGroupController;
use Middag\Framework\Tests\Http\Fixture\AttributeRouting\InvokableController;
use Middag\Framework\Tests\Http\Fixture\AttributeRouting\ListRequirementsController;
use Middag\Framework\Tests\Http\Fixture\AttributeRouting\MergingGroupController;
use Middag\Framework\Tests\Http\Fixture\AttributeRouting\RouteArgumentsController;
use Middag\Framework\Tests\Http\Routing\Support\ControllerServices;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Every #[Route] argument reaches the Symfony route as Symfony's own
 * attribute loader builds it, and `_controller` stays `[class, method]`.
 *
 * @internal
 */
#[CoversClass(RouteLoader::class)]
#[CoversClass(AttributeRouteControllerLoader::class)]
final class RouteLoaderAttributeTest extends TestCase
{
    #[Test]
    public function methodArgumentsReachTheRoute(): void
    {
        $route = $this->route(RouteArgumentsController::class, 'items.show');

        $this->assertSame('/items/{id}', $route->getPath());
        $this->assertSame(['GET'], $route->getMethods());
        $this->assertSame(['id' => '\d+'], $route->getRequirements());
        $this->assertSame('info', $route->getDefault('tab'));
        $this->assertSame('yes', $route->getOption('custom'));
        $this->assertSame([RouteArgumentsController::class, 'show'], $route->getDefault('_controller'));
    }

    #[Test]
    public function hostSchemesAndConditionAreKept(): void
    {
        $this->assertSame('api.example.test', $this->route(RouteArgumentsController::class, 'hosted')->getHost());
        $this->assertSame(['https'], $this->route(RouteArgumentsController::class, 'secure')->getSchemes());
        $this->assertSame(
            "request.headers.get('X-Probe') == 'yes'",
            $this->route(RouteArgumentsController::class, 'conditioned')->getCondition(),
        );
    }

    #[Test]
    public function utf8IsAnOptionOfTheRoute(): void
    {
        $route = $this->route(RouteArgumentsController::class, 'cafe');

        $this->assertTrue($route->getOption('utf8'));
        $this->assertSame('/café', $route->getPath());
    }

    #[Test]
    public function aMethodParameterDefaultMakesThePlaceholderOptional(): void
    {
        $this->assertSame(1, $this->route(RouteArgumentsController::class, 'pages')->getDefault('page'));
    }

    #[Test]
    public function repeatedUnnamedRoutesGetNumberedGeneratedNames(): void
    {
        $base = strtolower(str_replace('\\', '_', RouteArgumentsController::class)) . '_repeated';
        $routes = $this->load(RouteArgumentsController::class);

        $this->assertSame('/first', $routes->get($base)?->getPath());
        $this->assertSame('/second', $routes->get($base . '_1')?->getPath());
    }

    #[Test]
    public function priorityOrdersTheCollection(): void
    {
        $names = array_keys($this->load(RouteArgumentsController::class)->all());

        $this->assertSame('blog.latest', $names[0], 'the route with the highest priority comes first');
        $this->assertSame(10, $this->load(RouteArgumentsController::class)->getPriority('blog.latest'));
    }

    #[Test]
    public function aliasesAndClassMethodAliasesAreRegistered(): void
    {
        $routes = $this->load(RouteArgumentsController::class);

        $this->assertSame('aliased', $routes->getAlias('aliased.legacy')?->getId());
        $this->assertSame('aliased', $routes->getAlias(RouteArgumentsController::class . '::aliased')?->getId());
    }

    #[Test]
    public function localizedPathsRegisterOneRoutePerLocale(): void
    {
        $routes = $this->load(RouteArgumentsController::class);

        $this->assertNull($routes->get('about'));
        $english = $routes->get('about.en');
        $french = $routes->get('about.fr');
        $this->assertNotNull($english);
        $this->assertNotNull($french);
        $this->assertSame('/about', $english->getPath());
        $this->assertSame('/a-propos', $french->getPath());
        $this->assertSame('fr', $french->getDefault('_locale'));
        $this->assertSame('about', $french->getDefault('_canonical_route'));
        $this->assertSame([RouteArgumentsController::class, 'about'], $french->getDefault('_controller'));
    }

    #[Test]
    public function aRouteBoundToAnEnvironmentIsSkippedWithoutOne(): void
    {
        $this->assertNull($this->load(RouteArgumentsController::class)->get('dev_only'));
    }

    #[Test]
    public function withoutAnEnvOnlyRoutesWithoutEnvAreLoaded(): void
    {
        $this->assertSame(['env.any'], array_keys($this->load(EnvironmentRoutesController::class)->all()));
        $this->assertSame([], $this->load(DevToolsController::class)->all());
    }

    #[Test]
    public function theDevEnvKeepsDevRoutesAndSkipsTheOthers(): void
    {
        $this->assertSame(
            ['env.dev', 'env.dev_or_test', 'env.any'],
            array_keys($this->load(EnvironmentRoutesController::class, 'dev')->all()),
        );
        $this->assertNotNull($this->load(RouteArgumentsController::class, 'dev')->get('dev_only'));
    }

    #[Test]
    public function theProdEnvKeepsProdRoutesAndSkipsTheOthers(): void
    {
        $this->assertSame(
            ['env.prod', 'env.any'],
            array_keys($this->load(EnvironmentRoutesController::class, 'prod')->all()),
        );
    }

    #[Test]
    public function aClassLevelEnvAppliesToEveryRouteOfTheClass(): void
    {
        $this->assertSame(['dev_tools.status'], array_keys($this->load(DevToolsController::class, 'dev')->all()));
        $this->assertSame([], $this->load(DevToolsController::class, 'test')->all());
        $this->assertSame([], $this->load(DevToolsController::class, 'prod')->all());
    }

    #[Test]
    public function classLevelRouteMergesWithTheMethodRoute(): void
    {
        $index = $this->route(GroupedController::class, 'api.index');
        $item = $this->route(GroupedController::class, 'api.item');

        $this->assertSame('/api', $index->getPath(), 'an empty method path under a prefix adds no trailing slash');
        $this->assertSame(['GET'], $index->getMethods());
        $this->assertSame(['id' => '\d+'], $index->getRequirements());
        $this->assertSame('json', $index->getDefault('format'));

        $this->assertSame('/api/items/{id}', $item->getPath());
        $this->assertSame(['GET', 'HEAD'], $item->getMethods(), 'class and method methods are merged');
        $this->assertSame('xml', $item->getDefault('format'), 'a method default overrides the class default');
    }

    #[Test]
    public function classLevelHostSchemesConditionAndOptionsApplyUnlessOverridden(): void
    {
        $dashboard = $this->route(HostGroupController::class, 'admin_dashboard');
        $reports = $this->route(HostGroupController::class, 'admin_reports');

        $this->assertSame('/admin/dashboard', $dashboard->getPath());
        $this->assertSame('admin.example.test', $dashboard->getHost());
        $this->assertSame(['https'], $dashboard->getSchemes());
        $this->assertSame('context.getMethod() == "GET"', $dashboard->getCondition());
        $this->assertSame('admin', $dashboard->getOption('group'));

        $this->assertSame('reports.example.test', $reports->getHost());
        $this->assertSame('true', $reports->getCondition());
        $this->assertSame(['https'], $reports->getSchemes());
    }

    #[Test]
    public function aClassRouteGivesThePathAndNamePrefixToARouteWithoutAName(): void
    {
        $routes = $this->load(MergingGroupController::class);

        $this->assertSame('/shop/items/{id}/{slug}', $routes->get('shop.item')?->getPath());
        $unnamed = $routes->get('shop.middag_framework_tests_http_fixture_attributerouting_merginggroupcontroller_list');
        $this->assertNotNull($unnamed, 'an unnamed method route takes the class name prefix before its generated name');
        $this->assertSame('/shop/list', $unnamed->getPath());
    }

    #[Test]
    public function classAndMethodMethodsAreMergedAndAClassOnlyRouteKeepsTheClassMethods(): void
    {
        $this->assertSame(['GET', 'POST'], $this->route(MergingGroupController::class, 'shop.item')->getMethods());
        $this->assertSame(['GET'], $this->unnamedList()->getMethods());
    }

    #[Test]
    public function classAndMethodSchemesAreMerged(): void
    {
        $this->assertSame(['https', 'http'], $this->route(MergingGroupController::class, 'shop.item')->getSchemes());
        $this->assertSame(['https'], $this->unnamedList()->getSchemes());
    }

    #[Test]
    public function requirementsAreMergedKeyByKeyAndTheMethodWinsForTheSameKey(): void
    {
        $this->assertSame(
            ['id' => '[0-9a-f]+', 'slug' => '[a-z]+'],
            $this->route(MergingGroupController::class, 'shop.item')->getRequirements(),
        );
    }

    #[Test]
    public function defaultsAreMergedKeyByKeyAndTheMethodWinsForTheSameKey(): void
    {
        $item = $this->route(MergingGroupController::class, 'shop.item');

        $this->assertSame('xml', $item->getDefault('format'));
        $this->assertSame(1, $item->getDefault('page'), 'a class default the method does not set is kept');
        $this->assertSame([MergingGroupController::class, 'item'], $item->getDefault('_controller'));
    }

    #[Test]
    public function optionsAreMergedKeyByKeyAndTheMethodWinsForTheSameKey(): void
    {
        $item = $this->route(MergingGroupController::class, 'shop.item');

        $this->assertSame('shop', $item->getOption('group'));
        $this->assertSame(2, $item->getOption('weight'));
    }

    #[Test]
    public function theMergedRouteMatchesOnlyWithTheMergedMethodsAndRequirements(): void
    {
        $routes = $this->load(MergingGroupController::class);
        $matcher = static fn (string $method): UrlMatcher => new UrlMatcher($routes, new RequestContext(method: $method, scheme: 'https'));

        $this->assertSame('shop.item', $matcher('POST')->match('/shop/items/ab12/books')['_route']);
        $this->assertSame('shop.item', $matcher('GET')->match('/shop/items/ab12/books')['_route']);

        try {
            $matcher('DELETE')->match('/shop/items/ab12/books');
            $this->fail('a method neither the class nor the method declares is refused');
        } catch (MethodNotAllowedException $methodNotAllowedException) {
            $this->assertSame(['GET', 'POST'], $methodNotAllowedException->getAllowedMethods());
        }

        $this->expectException(ResourceNotFoundException::class);
        $matcher('GET')->match('/shop/items/ab12/Books'); // the class requirement on slug still applies
    }

    #[Test]
    public function anInvokableClassWithAClassRouteTargetsInvoke(): void
    {
        $routes = $this->load(InvokableController::class);
        $route = $routes->get('invoke');

        $this->assertNotNull($route);
        $this->assertSame('/invoke', $route->getPath());
        $this->assertSame([InvokableController::class, '__invoke'], $route->getDefault('_controller'));
        $this->assertSame('invoke', $routes->getAlias(InvokableController::class)?->getId());
    }

    #[Test]
    public function requirementsWithoutAPlaceholderKeyAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A placeholder name must be a string');

        $this->load(ListRequirementsController::class);
    }

    #[Test]
    public function routesAreAddedToTheGivenCollectionNextToExistingOnes(): void
    {
        $routes = new RouteCollection();
        $routes->add('manual', new Route('/manual'));

        (new RouteLoader())->loadRoutes($routes, ControllerServices::builder(InvokableController::class), InvokableController::class);

        $this->assertNotNull($routes->get('manual'), 'a route added by hand stays');
        $this->assertNotNull($routes->get('invoke'));
    }

    #[Test]
    public function aConditionWithoutTheExpressionLanguageFailsWhenTheRouteLoads(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Unable to use expressions as the Symfony ExpressionLanguage component is not installed. Try running "composer require symfony/expression-language".');

        (new AttributeRouteControllerLoader(null, false))->load(RouteArgumentsController::class);
    }

    #[Test]
    public function aClassLevelConditionWithoutTheExpressionLanguageFailsWhenTheRouteLoads(): void
    {
        $this->expectException(LogicException::class);

        (new AttributeRouteControllerLoader(null, false))->load(HostGroupController::class);
    }

    #[Test]
    public function routesWithoutAConditionLoadWithoutTheExpressionLanguage(): void
    {
        $routes = (new AttributeRouteControllerLoader(null, false))->load(GroupedController::class);

        $this->assertSame(['api.index', 'api.item'], array_keys($routes->all()));
    }

    private function unnamedList(): Route
    {
        return $this->route(MergingGroupController::class, 'shop.middag_framework_tests_http_fixture_attributerouting_merginggroupcontroller_list');
    }

    private function route(string $className, string $name): Route
    {
        $route = $this->load($className)->get($name);
        $this->assertNotNull($route, sprintf('route "%s" should be registered', $name));

        return $route;
    }

    /**
     * @param class-string $className
     */
    private function load(string $className, ?string $env = null): RouteCollection
    {
        $routes = new RouteCollection();
        (new RouteLoader($env))->loadRoutes($routes, ControllerServices::builder($className), $className);

        return $routes;
    }
}
