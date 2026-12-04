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

use Middag\Framework\Http\EventListener\InertiaResponseListener;
use Middag\Framework\Tests\Http\Fixture\GatedController;
use Middag\Framework\Tests\Http\Support\ContainerKernel;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Every kernel-emitted response varies on X-Inertia, so a shared
 * cache never serves a document navigation a JSON page object (or vice versa)
 * for one URL. Covers both the happy path and a kernel-generated error.
 *
 * @internal
 */
#[CoversClass(InertiaResponseListener::class)]
final class KernelVaryTest extends TestCase
{
    #[Test]
    public function okResponseCarriesInertiaVary(): void
    {
        $response = $this->dispatch(requestPath: '/open');

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('X-Inertia', $response->getHeaderLine('Vary'));
    }

    #[Test]
    public function notFoundResponseAlsoCarriesInertiaVary(): void
    {
        // No route matches /missing → 404; it must still carry the Vary header so
        // an error page is cached per request type too.
        $response = $this->dispatch(requestPath: '/missing');

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('X-Inertia', $response->getHeaderLine('Vary'));
    }

    private function dispatch(string $requestPath): ResponseInterface
    {
        $routes = new RouteCollection();
        $routes->add('open', new Route('/open', ['_controller' => [GatedController::class, 'open']]));

        return ContainerKernel::build($routes, [GatedController::class])->handle(new ServerRequest('GET', $requestPath));
    }
}
