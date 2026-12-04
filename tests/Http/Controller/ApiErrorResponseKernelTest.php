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
use Middag\Framework\Http\Response\ErrorEnvelope;
use Middag\Framework\Tests\Http\Fixture\ErrorApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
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
#[CoversClass(ErrorEnvelope::class)]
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

    #[Test]
    #[DataProvider('errorCodeTable')]
    public function eachStatusAnswersTheCodeOfTheTable(string $method, string $path, int $status, string $code): void
    {
        $response = $this->kernel(null)->handle((new ServerRequest($method, $path))->withHeader('Accept', 'application/json'));
        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame($status, $response->getStatusCode());
        $this->assertIsArray($body);
        $this->assertSame($code, $body['error'] ?? null);
        $this->assertArrayNotHasKey('error_code', $body);
    }

    /**
     * One row per line of the error code table in API-STABILITY.md
     * ("Error responses").
     *
     * @return iterable<string, array{string, string, int, string}>
     */
    public static function errorCodeTable(): iterable
    {
        yield '5xx from a MiddagException' => ['GET', '/middag-server-error', 500, 'server_error'];

        yield '5xx from a Symfony HTTP exception' => ['GET', '/unavailable', 503, 'server_error'];

        yield '5xx from an untyped throwable' => ['GET', '/untyped', 500, 'server_error'];

        yield '5xx from errorResponse()' => ['GET', '/server-error', 500, 'server_error'];

        yield '401 from a MiddagAuthenticationException' => ['GET', '/unauthenticated', 401, 'unauthorized'];

        yield '401 from unauthorized()' => ['GET', '/helper-unauthorized', 401, 'unauthorized'];

        yield '403 from a MiddagAuthorizationException' => ['GET', '/denied', 403, 'forbidden'];

        yield '403 from forbidden()' => ['GET', '/helper-forbidden', 403, 'forbidden'];

        yield '404 from notFound()' => ['GET', '/missing', 404, 'not_found'];

        yield '404 without a route' => ['GET', '/no-such-route', 404, 'not_found'];

        yield '405 for a method the route refuses' => ['POST', '/missing', 405, 'method_not_allowed'];

        yield '422 from a MiddagValidationException' => ['GET', '/invalid', 422, 'validation_failed'];

        yield '422 from errorResponse()' => ['GET', '/helper-unprocessable', 422, 'validation_failed'];

        yield 'other 4xx from a Symfony HTTP exception' => ['GET', '/conflict', 409, 'http_error'];

        yield 'other 4xx from errorResponse()' => ['GET', '/client-error', 400, 'http_error'];
    }

    #[Test]
    public function theCsrfCodeIsReservedAndNoStatusMapsToIt(): void
    {
        $this->assertSame('csrf_token_mismatch', ErrorEnvelope::CSRF_TOKEN_MISMATCH);

        foreach (range(100, 599) as $status) {
            $this->assertNotSame(ErrorEnvelope::CSRF_TOKEN_MISMATCH, ErrorEnvelope::errorCode($status), (string) $status);
        }

        $this->assertSame('forbidden', ErrorEnvelope::errorCode(403));
    }

    #[Test]
    public function aServerErrorNeverCarriesTheExceptionMessageWithoutDebug(): void
    {
        $body = $this->body($this->kernel(null), '/middag-server-error');

        $this->assertSame(['success' => false, 'error' => 'server_error', 'message' => 'Server Error'], $body);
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
        $routes->add('missing', new Route('/missing', ['_controller' => [ErrorApiController::class, 'missing']], methods: ['GET']));

        foreach (['unauthenticated', 'denied', 'invalid', 'conflict', 'untyped', 'unavailable'] as $action) {
            $routes->add($action, new Route('/' . $action, ['_controller' => [ErrorApiController::class, $action]]));
        }

        $routes->add('middag_server_error', new Route('/middag-server-error', ['_controller' => [ErrorApiController::class, 'middagServerError']]));
        $routes->add('helper_unauthorized', new Route('/helper-unauthorized', ['_controller' => [ErrorApiController::class, 'helperUnauthorized']]));
        $routes->add('helper_forbidden', new Route('/helper-forbidden', ['_controller' => [ErrorApiController::class, 'helperForbidden']]));
        $routes->add('helper_unprocessable', new Route('/helper-unprocessable', ['_controller' => [ErrorApiController::class, 'helperUnprocessable']]));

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
