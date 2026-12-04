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

use LogicException;
use Middag\Framework\Http\Routing\RouteLoader;
use Middag\Framework\Tests\Http\Routing\Support\ControllerServices;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * `#[Cache]` with an expression (`etag`, `lastModified`, `if`) needs
 * `symfony/expression-language`. Without the package the routes fail when they
 * load, with a message that names the package, as a route `condition` already
 * does; with the package the `ETag` header is produced.
 *
 * @internal
 */
#[CoversClass(RouteLoader::class)]
final class CacheAttributeExpressionTest extends TestCase
{
    #[Test]
    #[RunInSeparateProcess]
    public function withoutTheExpressionLanguageTheRoutesFailToLoadNamingThePackage(): void
    {
        $this->hideTheExpressionLanguage();

        self::assertFalse(class_exists(ExpressionLanguage::class), 'the package is hidden from the autoloader');

        try {
            (new RouteLoader())->loadRoutes(new RouteCollection(), ControllerServices::builder(ExpressionCacheController::class), ExpressionCacheController::class);
            self::fail('The load should fail.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('symfony/expression-language', $logicException->getMessage());
            self::assertStringContainsString('etag', $logicException->getMessage());
            self::assertStringContainsString('expression', $logicException->getMessage());
            self::assertStringContainsString('ExpressionCacheController::tagged', $logicException->getMessage());
        }
    }

    #[Test]
    #[RunInSeparateProcess]
    public function aClosureOrADateNeedsNoExpressionLanguage(): void
    {
        $this->hideTheExpressionLanguage();

        $routes = new RouteCollection();
        (new RouteLoader())->loadRoutes($routes, ControllerServices::builder(PlainCacheController::class), PlainCacheController::class);

        self::assertCount(1, $routes);
    }

    #[Test]
    public function withTheExpressionLanguageTheETagIsProduced(): void
    {
        $response = KernelHarness::create()
            ->controller(ExpressionCacheController::class)
            ->route('tagged', '/tagged/{id}', [ExpressionCacheController::class, 'tagged'], ['GET'])
            ->handle(new ServerRequest('GET', '/tagged/7'));

        self::assertSame(200, $response->getStatusCode());
        self::assertMatchesRegularExpression('/^"[0-9a-f]+"$/', $response->getHeaderLine('ETag'));
    }

    #[Test]
    public function aMatchingIfNoneMatchAnswers304BeforeTheActionRuns(): void
    {
        $harness = KernelHarness::create()
            ->controller(ExpressionCacheController::class)
            ->route('tagged', '/tagged/{id}', [ExpressionCacheController::class, 'tagged'], ['GET']);

        $first = $harness->handle(new ServerRequest('GET', '/tagged/7'));
        ExpressionCacheController::$runs = 0;

        $second = $harness->handle((new ServerRequest('GET', '/tagged/7'))->withHeader('If-None-Match', $first->getHeaderLine('ETag')));

        self::assertSame(304, $second->getStatusCode());
        self::assertSame(0, ExpressionCacheController::$runs);
    }

    /**
     * Makes `class_exists()` false for the package by wrapping the registered
     * autoloaders, with no mock of the loader or the listener.
     */
    private function hideTheExpressionLanguage(): void
    {
        $loaders = spl_autoload_functions();

        foreach ($loaders as $loader) {
            spl_autoload_unregister($loader);
        }

        spl_autoload_register(static function (string $class) use ($loaders): void {
            if (str_starts_with($class, 'Symfony\Component\ExpressionLanguage\\')) {
                return;
            }

            foreach ($loaders as $loader) {
                $loader($class);

                if (class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false) || enum_exists($class, false)) {
                    return;
                }
            }
        });
    }
}

/**
 * @internal
 */
final class ExpressionCacheController
{
    public static int $runs = 0;

    #[Route('/tagged/{id}', name: 'tagged', methods: ['GET'])]
    #[Cache(etag: 'request.attributes.get("id")')]
    public function tagged(Request $request, string $id): Response
    {
        ++self::$runs;

        return new Response('tagged ' . $id);
    }
}

/**
 * @internal
 */
final class PlainCacheController
{
    #[Route('/plain', name: 'plain', methods: ['GET'])]
    #[Cache(maxage: 60)]
    public function plain(): Response
    {
        return new Response('plain');
    }
}
