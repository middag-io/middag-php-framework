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

use Middag\Framework\Exception\MiddagNotFoundException;
use Middag\Framework\Http\Contract\HttpKernelInterface;
use Middag\Framework\Http\HttpKernel;
use Middag\Framework\Http\Response\ThrowableResponseMapper;
use Middag\Framework\Http\StandaloneKernel;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response as PsrResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request as SfRequest;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Throwable;

/**
 * The StandaloneKernel honours the debug flag instead of always masking the
 * stack trace behind a bare 500, prepares every response it returns for the
 * request, as Symfony's ResponseListener does, maps a throwable that escapes
 * the inner handler as HttpKernel maps it (logging a 5xx), and lets it
 * propagate when $catch is false, as Symfony's HttpKernel does.
 *
 * @internal
 */
#[CoversClass(StandaloneKernel::class)]
#[CoversClass(ThrowableResponseMapper::class)]
final class StandaloneKernelTest extends TestCase
{
    private string $errorLog = '';

    private false|string $previousErrorLog = false;

    protected function setUp(): void
    {
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'standalone-kernel-log');
        $this->previousErrorLog = ini_set('error_log', $this->errorLog);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', false === $this->previousErrorLog ? '' : $this->previousErrorLog);
        @unlink($this->errorLog);
    }

    #[Test]
    public function convertsTheInnerPsrResponseToAnHttpFoundationResponse(): void
    {
        $kernel = new StandaloneKernel($this->succeedingInner(201, 'created ok'));

        $response = $kernel->handle(SfRequest::create('/'));

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('created ok', (string) $response->getContent());
    }

    #[Test]
    public function debugModeRendersTheStackTrace(): void
    {
        $kernel = new StandaloneKernel($this->throwingInner('boom in handler'), debug: true);

        $response = $kernel->handle(SfRequest::create('/'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString('boom in handler', (string) $response->getContent());
        $this->assertStringContainsString('Stack', (string) $response->getContent());
    }

    #[Test]
    public function productionModeHidesTheTrace(): void
    {
        $kernel = new StandaloneKernel($this->throwingInner('boom in handler'), debug: false);

        $response = $kernel->handle(SfRequest::create('/'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('Server Error', (string) $response->getContent());
        $this->assertStringNotContainsString('boom in handler', (string) $response->getContent());
    }

    #[Test]
    public function aServerErrorIsLogged(): void
    {
        $kernel = new StandaloneKernel($this->throwingInner('boom in middleware'), debug: false);

        $kernel->handle(SfRequest::create('/'));

        $this->assertStringContainsString('Unhandled exception rendered as 500: boom in middleware', (string) file_get_contents($this->errorLog));
    }

    #[Test]
    public function aSymfonyHttpExceptionKeepsItsStatusAndHeaders(): void
    {
        $kernel = new StandaloneKernel($this->innerThrowing(new HttpException(503, 'down', null, ['Retry-After' => '30'])));

        $response = $kernel->handle(SfRequest::create('/'));

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('30', $response->headers->get('Retry-After'));
        $this->assertSame('Service Unavailable', (string) $response->getContent());
    }

    #[Test]
    public function aClientErrorShowsItsMessageAndIsNotLogged(): void
    {
        $kernel = new StandaloneKernel($this->innerThrowing(new AccessDeniedHttpException('No entry')));

        $response = $kernel->handle(SfRequest::create('/'));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('No entry', (string) $response->getContent());
        $this->assertSame('', (string) file_get_contents($this->errorLog));
    }

    #[Test]
    public function aRequestExceptionIsABadRequest(): void
    {
        $kernel = new StandaloneKernel($this->innerThrowing(new SuspiciousOperationException('Untrusted host evil.test')));

        $response = $kernel->handle(SfRequest::create('/'));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Bad Request', (string) $response->getContent());
    }

    #[Test]
    public function aTypedFrameworkExceptionKeepsItsStatusAndAJsonClientGetsJson(): void
    {
        $kernel = new StandaloneKernel($this->innerThrowing(new MiddagNotFoundException('Ticket 9 not found')));
        $request = SfRequest::create('/');
        $request->headers->set('Accept', 'application/json');

        $response = $kernel->handle($request);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(
            ['success' => false, 'error' => 'framework_error', 'message' => 'Ticket 9 not found'],
            json_decode((string) $response->getContent(), true),
        );
    }

    #[Test]
    public function withoutCatchAnErrorInsideTheHttpKernelPropagates(): void
    {
        $kernel = new StandaloneKernel($this->httpKernel(static function (): never {
            throw new RuntimeException('boom in action');
        }));

        try {
            $kernel->handle(SfRequest::create('/run'), catch: false);
            $this->fail('The throwable should propagate.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('boom in action', $runtimeException->getMessage());
        }
    }

    #[Test]
    public function withoutCatchARoutingFailureInsideTheHttpKernelPropagatesAsNotFound(): void
    {
        $kernel = new StandaloneKernel($this->httpKernel(static fn (): JsonResponse => new JsonResponse([])));

        $this->expectException(NotFoundHttpException::class);

        $kernel->handle(SfRequest::create('/missing'), catch: false);
    }

    #[Test]
    public function withoutCatchARequestExceptionPropagatesAsBadRequest(): void
    {
        $kernel = new StandaloneKernel($this->innerThrowing(new SuspiciousOperationException('Untrusted host')));

        $this->expectException(BadRequestHttpException::class);

        $kernel->handle(SfRequest::create('/'), catch: false);
    }

    #[Test]
    public function withCatchAnErrorInsideTheHttpKernelIsStillAResponse(): void
    {
        $kernel = new StandaloneKernel($this->httpKernel(static function (): never {
            throw new RuntimeException('boom in action');
        }));

        $response = $kernel->handle(SfRequest::create('/run'));

        $this->assertSame(500, $response->getStatusCode());
    }

    #[Test]
    public function theNoCatchFlagNeverReachesTheHandler(): void
    {
        $kernel = new StandaloneKernel($this->httpKernel(
            static fn (SfRequest $request): JsonResponse => new JsonResponse(array_keys($request->attributes->all())),
        ));

        $response = $kernel->handle(SfRequest::create('/run'), catch: false);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotContains(ThrowableResponseMapper::NO_CATCH_ATTRIBUTE, json_decode((string) $response->getContent(), true));
    }

    #[Test]
    public function withoutCatchTheThrowablePropagates(): void
    {
        $kernel = new StandaloneKernel($this->throwingInner('boom'), debug: false);

        $this->expectException(RuntimeException::class);
        $kernel->handle(SfRequest::create('/'), catch: false);
    }

    #[Test]
    public function headResponseFromAnyInnerHandlerHasNoBody(): void
    {
        $kernel = new StandaloneKernel($this->succeedingInner(200, 'payload'));

        $response = $kernel->handle(SfRequest::create('/', 'HEAD'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('', (string) $response->getContent());
        $this->assertSame('text/html; charset=UTF-8', $response->headers->get('Content-Type'));
    }

    #[Test]
    public function errorResponseIsPreparedForAHeadRequest(): void
    {
        $kernel = new StandaloneKernel($this->throwingInner('boom'), debug: false);

        $response = $kernel->handle(SfRequest::create('/', 'HEAD'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('', (string) $response->getContent());
    }

    private function succeedingInner(int $status, string $body): HttpKernelInterface
    {
        return new readonly class($status, $body) implements HttpKernelInterface {
            public function __construct(
                private int $status,
                private string $body,
            ) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new PsrResponse($this->status, [], $this->body);
            }
        };
    }

    private function httpKernel(callable $action): HttpKernel
    {
        $routes = new RouteCollection();
        $routes->add('run', new Route('/run', ['_controller' => $action]));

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
            false,
        );
    }

    private function innerThrowing(Throwable $throwable): HttpKernelInterface
    {
        return new readonly class($throwable) implements HttpKernelInterface {
            public function __construct(private Throwable $throwable) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw $this->throwable;
            }
        };
    }

    private function throwingInner(string $message): HttpKernelInterface
    {
        return new readonly class($message) implements HttpKernelInterface {
            public function __construct(private string $message) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new RuntimeException($this->message);
            }
        };
    }
}
