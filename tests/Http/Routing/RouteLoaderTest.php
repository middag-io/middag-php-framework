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
use Middag\Framework\Http\Routing\RouteLoader;
use Middag\Framework\Tests\Http\Fixture\Discovery\AbstractRoutedController;
use Middag\Framework\Tests\Http\Fixture\PrefixedController;
use Middag\Framework\Tests\Http\Routing\Support\ControllerServices;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Class-level #[Route] contributes a path + name prefix, the generated name
 * fallback is fully-qualified (collision-resistant), and an explicit class
 * that cannot be loaded is refused.
 *
 * @internal
 */
#[CoversClass(RouteLoader::class)]
final class RouteLoaderTest extends TestCase
{
    #[Test]
    public function classPrefixComposesPathAndName(): void
    {
        $routes = $this->load();

        $users = $routes->get('admin.users');
        $this->assertNotNull($users);
        $this->assertSame('/admin/users', $users->getPath());
    }

    #[Test]
    public function nameFallbackIsFullyQualifiedAndPrefixed(): void
    {
        $routes = $this->load();

        $expected = 'admin.' . strtolower(str_replace('\\', '_', PrefixedController::class) . '_stats');
        $stats = $routes->get($expected);

        $this->assertNotNull($stats, 'fallback route name should be the FQCN slug with the class name prefix');
        $this->assertSame('/admin/stats', $stats->getPath());
    }

    #[Test]
    public function aNullClassNameLoadsNothing(): void
    {
        $routes = new RouteCollection();
        (new RouteLoader())->loadRoutes($routes, ControllerServices::everything());

        $this->assertCount(0, $routes);
    }

    #[Test]
    public function aMissingClassIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Class "Totally\Missing\Controller" does not exist.');

        (new RouteLoader())->loadRoutes(new RouteCollection(), ControllerServices::everything(), 'Totally\Missing\Controller');
    }

    #[Test]
    public function anAbstractClassIsRefusedAndNeverRegistered(): void
    {
        $container = ControllerServices::builder();

        try {
            (new RouteLoader())->loadRoutes(new RouteCollection(), $container, AbstractRoutedController::class);
            $this->fail('an abstract class must be refused');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertStringContainsString('is abstract', $invalidArgumentException->getMessage());
        }

        $this->assertFalse($container->has(AbstractRoutedController::class));
    }

    #[Test]
    public function theLoaderAddsNoDefinitionToAContainerBuilder(): void
    {
        $container = ControllerServices::builder(PrefixedController::class);
        $before = array_keys($container->getDefinitions());

        (new RouteLoader())->loadRoutes(new RouteCollection(), $container, PrefixedController::class);

        $this->assertSame($before, array_keys($container->getDefinitions()));
    }

    #[Test]
    public function constructorAndDestructorAreSkippedAndNoClassPrefixLeavesPathBare(): void
    {
        $controller = new class {
            public function __construct() {}

            public function __destruct() {}

            #[Route('/thing', name: 'thing')]
            public function index(): void {}
        };

        $routes = new RouteCollection();
        (new RouteLoader())->loadRoutes($routes, ControllerServices::everything(), $controller::class);

        $route = $routes->get('thing');
        $this->assertNotNull($route, 'the #[Route] method is registered while __construct/__destruct are skipped');
        // No class-level #[Route]: the method path is used as is.
        $this->assertSame('/thing', $route->getPath());
    }

    private function load(): RouteCollection
    {
        $routes = new RouteCollection();
        (new RouteLoader())->loadRoutes($routes, ControllerServices::everything(), PrefixedController::class);

        return $routes;
    }
}
