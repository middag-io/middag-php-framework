<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Controller;

use Middag\Framework\Http\Controller\ApiResponses;
use Middag\Framework\Http\HttpKernel;
use Middag\Framework\Tests\Http\Fixture\ErrorApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The API error helpers through the kernel: one envelope with the exception
 * renderer, and a `debug` field that follows the kernel's debug flag.
 *
 * @internal
 */
#[CoversClass(HttpKernel::class)]
#[CoversTrait(ApiResponses::class)]
final class ApiErrorResponseKernelTest extends TestCase
{
    #[Test]
    public function aServerErrorCarriesDebugOnlyWhenTheKernelRunsWithDebug(): void
    {
        $withDebug = $this->body($this->kernel(true), '/server-error');
        $this->assertSame(['step' => 'parse'], $withDebug['debug'] ?? null);

        foreach ([null, false] as $debug) {
            $this->assertArrayNotHasKey('debug', $this->body($this->kernel($debug), '/server-error'));
        }
    }

    #[Test]
    public function aClientErrorNeverCarriesDebug(): void
    {
        $this->assertArrayNotHasKey('debug', $this->body($this->kernel(true), '/client-error'));
    }

    #[Test]
    public function errorResponseWritesTheEnvelopeOfTheExceptionRenderer(): void
    {
        $kernel = $this->kernel(null);

        $this->assertSame(
            ['success' => false, 'error' => 'not_found', 'message' => 'Ticket 9 not found'],
            $this->body($kernel, '/missing'),
        );
        $this->assertSame(
            ['success' => false, 'error' => 'not_found', 'message' => 'Route not found'],
            $this->body($kernel, '/no-such-route'),
        );
        $this->assertSame(
            ['success' => false, 'error' => 'http_error', 'message' => 'Bad input'],
            $this->body($kernel, '/client-error'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function body(HttpKernel $kernel, string $path): array
    {
        $response = $kernel->handle((new ServerRequest('GET', $path))->withHeader('Accept', 'application/json'));
        $decoded = json_decode((string) $response->getBody(), true);
        $this->assertIsArray($decoded);

        // @var array<string, mixed> $decoded
        return $decoded;
    }

    private function kernel(?bool $debug): HttpKernel
    {
        $routes = new RouteCollection();
        $routes->add('server_error', new Route('/server-error', ['_controller' => [ErrorApiController::class, 'serverError']]));
        $routes->add('client_error', new Route('/client-error', ['_controller' => [ErrorApiController::class, 'clientError']]));
        $routes->add('missing', new Route('/missing', ['_controller' => [ErrorApiController::class, 'missing']]));

        $psr17 = new Psr17Factory();

        return new HttpKernel(
            new class implements ContainerInterface {
                public function get(string $id): mixed
                {
                    throw new RuntimeException('Unbound service: ' . $id);
                }

                public function has(string $id): bool
                {
                    return false;
                }
            },
            $routes,
            new RequestContext(),
            new HttpFoundationFactory(),
            new PsrHttpFactory($psr17, $psr17, $psr17, $psr17),
            $debug,
        );
    }
}
