<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Fixture;

use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * A reference adapter router: the common surface of the framework over Symfony's
 * own generator, which throws instead of returning an empty string.
 *
 * @internal
 */
class FixtureRouter implements UrlGeneratorInterface
{
    private readonly RouteCollection $routes;

    private RequestContext $context;

    public function __construct()
    {
        $this->routes = new RouteCollection();
        $this->context = new RequestContext();
    }

    /**
     * @param array<string, string> $requirements
     * @param list<string>          $methods
     */
    public function register(
        string $name,
        string $path,
        string $controller,
        string $method,
        array $requirements = [],
        array $methods = [],
    ): void {
        $this->routes->add($name, new Route($path, ['_controller' => [$controller, $method]], $requirements, [], '', [], $methods));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function generateUrl(string $route, array $parameters = [], int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): string
    {
        return $this->generate($route, $parameters, $referenceType);
    }

    public function getRoutes(): RouteCollection
    {
        return $this->routes;
    }

    public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
    {
        return (new UrlGenerator($this->routes, $this->context))->generate($name, $parameters, $referenceType);
    }

    public function setContext(RequestContext $context): void
    {
        $this->context = $context;
    }

    public function getContext(): RequestContext
    {
        return $this->context;
    }
}
