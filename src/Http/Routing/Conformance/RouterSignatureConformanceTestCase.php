<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Routing\Conformance;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionNamedType;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\MissingMandatoryParametersException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RequestContextAwareInterface;
use Symfony\Component\Routing\RouteCollection;

/**
 * The router surface conformance kit (FW-024). The framework has no router
 * interface: each adapter keeps its own, and this kit fixes the part that is
 * the same in all of them.
 *
 * ```php
 * public function register(string $name, string $path, string $controller, string $method,
 *     array $requirements = [], array $methods = []): void;
 * public function generateUrl(string $route, array $parameters = [],
 *     int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): string;
 * public function getRoutes(): RouteCollection;
 * ```
 *
 * The router also implements Symfony's {@see UrlGeneratorInterface}, which
 * brings `generate()`, `getContext()` and `setContext()`. An empty `$methods`
 * list means any method. Generation never returns an empty string: an unknown
 * route, a missing mandatory parameter and a parameter that fails its
 * requirement throw Symfony's exceptions.
 *
 * `createRouter()` returns a router with no route registered, on each call.
 *
 * @api
 */
abstract class RouterSignatureConformanceTestCase extends TestCase
{
    private const string CONTROLLER = 'Kit\Controller';

    #[Test]
    final public function theRegisterSignatureIsTheCommonOne(): void
    {
        $method = $this->method('register');

        $this->assertSame(
            ['name:string', 'path:string', 'controller:string', 'method:string', 'requirements:array=[]', 'methods:array=[]'],
            $this->parameters($method),
        );
        $this->assertSame('void', $this->returnType($method));
    }

    #[Test]
    final public function theGenerateUrlSignatureIsTheCommonOne(): void
    {
        $method = $this->method('generateUrl');

        $this->assertSame(
            ['route:string', 'parameters:array=[]', 'referenceType:int=' . UrlGeneratorInterface::ABSOLUTE_PATH],
            $this->parameters($method),
        );
        $this->assertSame('string', $this->returnType($method));
    }

    #[Test]
    final public function theGetRoutesSignatureIsTheCommonOne(): void
    {
        $method = $this->method('getRoutes');

        $this->assertSame([], $this->parameters($method));
        $this->assertSame(RouteCollection::class, $this->returnType($method));
    }

    #[Test]
    final public function theRouterIsAUrlGeneratorWithAContext(): void
    {
        $router = $this->createRouter();

        $this->assertInstanceOf(UrlGeneratorInterface::class, $router);
        $this->assertInstanceOf(RequestContextAwareInterface::class, $router);
        $this->assertInstanceOf(RequestContext::class, $router->getContext());
    }

    #[Test]
    final public function aRouteRegisteredWithNoMethodsAnswersAnyMethod(): void
    {
        $router = $this->createRouter();
        $name = $this->uniqueName();
        $this->register($router, $name, '/kit/any', self::CONTROLLER, 'index');

        $route = $this->routes($router)->get($name);
        $this->assertNotNull($route);
        $this->assertSame([], $route->getMethods());

        foreach (['GET', 'POST', 'DELETE'] as $httpMethod) {
            $this->assertSame($name, $this->match($router, '/kit/any', $httpMethod)['_route'], $httpMethod);
        }
    }

    #[Test]
    final public function aRouteRegisteredWithPostAnswersOnlyPost(): void
    {
        $router = $this->createRouter();
        $name = $this->uniqueName();
        $this->register($router, $name, '/kit/post', self::CONTROLLER, 'store', [], ['post']);

        $route = $this->routes($router)->get($name);
        $this->assertNotNull($route);
        $this->assertSame(['POST'], $route->getMethods());
        $this->assertSame($name, $this->match($router, '/kit/post', 'POST')['_route']);

        $this->expectException(MethodNotAllowedException::class);
        $this->match($router, '/kit/post', 'GET');
    }

    #[Test]
    final public function generateUrlFillsAPathParameterAndPutsTheRestInTheQueryString(): void
    {
        $router = $this->createRouter();
        $name = $this->uniqueName();
        $this->register($router, $name, '/kit/items/{id}', self::CONTROLLER, 'show', ['id' => '\d+']);

        $url = $this->url($router, $name, ['id' => 12, 'page' => 3]);

        $this->assertStringEndsWith('/kit/items/12?page=3', $url);
        $this->assertSame($url, $router->generate($name, ['id' => 12, 'page' => 3]));
    }

    #[Test]
    final public function anAbsoluteUrlUsesTheSchemeHostAndBasePathOfTheContext(): void
    {
        $router = $this->createRouter();
        $name = $this->uniqueName();
        $this->register($router, $name, '/kit/absolute', self::CONTROLLER, 'index');
        $context = new RequestContext('/base', 'GET', 'kit.example.test', 'https');

        $router->setContext($context);

        $this->assertSame($context, $router->getContext());
        $this->assertSame(
            'https://kit.example.test/base/kit/absolute',
            $this->url($router, $name, [], UrlGeneratorInterface::ABSOLUTE_URL),
        );
        $this->assertSame('/base/kit/absolute', $this->url($router, $name));
    }

    #[Test]
    final public function anUnknownRouteThrowsAndIsNeverAnEmptyString(): void
    {
        $router = $this->createRouter();

        $this->expectException(RouteNotFoundException::class);

        $this->url($router, $this->uniqueName());
    }

    #[Test]
    final public function aMissingMandatoryParameterThrowsAndIsNeverAnEmptyString(): void
    {
        $router = $this->createRouter();
        $name = $this->uniqueName();
        $this->register($router, $name, '/kit/items/{id}', self::CONTROLLER, 'show');

        $this->expectException(MissingMandatoryParametersException::class);

        $this->url($router, $name);
    }

    #[Test]
    final public function aParameterThatFailsItsRequirementThrowsAndIsNeverAnEmptyString(): void
    {
        $router = $this->createRouter();
        $name = $this->uniqueName();
        $this->register($router, $name, '/kit/items/{id}', self::CONTROLLER, 'show', ['id' => '\d+']);

        $this->expectException(InvalidParameterException::class);

        $this->url($router, $name, ['id' => 'not-a-number']);
    }

    /**
     * A router with no route registered, built on each call.
     */
    abstract protected function createRouter(): UrlGeneratorInterface;

    private function uniqueName(): string
    {
        return 'kit_' . bin2hex(random_bytes(6));
    }

    /**
     * @return array<string, mixed>
     */
    private function match(UrlGeneratorInterface $router, string $path, string $httpMethod): array
    {
        $context = new RequestContext('', $httpMethod);

        return (new UrlMatcher($this->routes($router), $context))->match($path);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function url(UrlGeneratorInterface $router, string $route, array $parameters = [], int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): string
    {
        $this->assertTrue(method_exists($router, 'generateUrl'), 'The router has no generateUrl() method.');

        $url = $router->generateUrl($route, $parameters, $referenceType);
        $this->assertIsString($url);

        return $url;
    }

    private function routes(UrlGeneratorInterface $router): RouteCollection
    {
        $this->assertTrue(method_exists($router, 'getRoutes'), 'The router has no getRoutes() method.');

        $routes = $router->getRoutes();
        $this->assertInstanceOf(RouteCollection::class, $routes);

        return $routes;
    }

    /**
     * @param array<string, string> $requirements
     * @param list<string>          $methods
     */
    private function register(UrlGeneratorInterface $router, string $name, string $path, string $controller, string $method, array $requirements = [], array $methods = []): void
    {
        $this->assertTrue(method_exists($router, 'register'), 'The router has no register() method.');

        $router->register($name, $path, $controller, $method, $requirements, $methods);
    }

    private function method(string $name): ReflectionMethod
    {
        $router = $this->createRouter();
        $this->assertTrue(method_exists($router, $name), 'The router has no ' . $name . '() method.');

        return new ReflectionMethod($router, $name);
    }

    /**
     * @return list<string> `name:type` or `name:type=default`
     */
    private function parameters(ReflectionMethod $method): array
    {
        $parameters = [];

        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            $entry = $parameter->getName() . ':' . ($type instanceof ReflectionNamedType ? $type->getName() : '?');

            if ($parameter->isDefaultValueAvailable()) {
                $entry .= '=' . json_encode($parameter->getDefaultValue(), JSON_THROW_ON_ERROR);
            }

            $parameters[] = $entry;
        }

        return $parameters;
    }

    private function returnType(ReflectionMethod $method): string
    {
        $type = $method->getReturnType();

        return $type instanceof ReflectionNamedType ? $type->getName() : '?';
    }
}
