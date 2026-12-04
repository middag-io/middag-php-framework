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

use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\EventListener\ExceptionRenderListener;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Throwable;

/**
 * Client errors map as Symfony maps them: HttpFoundation request exceptions
 * become a 400, routing failures a NotFoundHttpException (404) or a
 * MethodNotAllowedHttpException (405 with Allow).
 *
 * @internal
 */
#[CoversClass(ExceptionRenderListener::class)]
final class KernelRequestErrorMappingTest extends TestCase
{
    /** @var list<array{string, string}> level and message of every record */
    private array $logged = [];

    #[Test]
    public function invalidHostIsABadRequest(): void
    {
        $request = (new ServerRequest('GET', '/payload'))
            ->withHeader('Host', 'bad host!')
            ->withHeader('Accept', 'application/json');

        $response = $this->handle($request);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('Bad Request', $response->getContent() ?: '');
        self::assertStringNotContainsString('bad host', $response->getContent() ?: '');
        $this->assertLoggedOnceBelowWarning();
    }

    #[Test]
    public function malformedJsonBodyIsABadRequest(): void
    {
        $request = (new ServerRequest('POST', '/payload', ['Content-Type' => 'application/json', 'Accept' => 'application/json'], '{'));

        $response = $this->handle($request);

        self::assertSame(400, $response->getStatusCode());
        $this->assertLoggedOnceBelowWarning();
    }

    #[Test]
    public function invalidMethodOverrideIsABadRequest(): void
    {
        $request = (new ServerRequest('POST', '/payload'))
            ->withHeader('X-HTTP-Method-Override', 'NOT VALID')
            ->withHeader('Accept', 'application/json');

        $response = $this->handle($request);

        self::assertSame(400, $response->getStatusCode());
        $this->assertLoggedOnceBelowWarning();
    }

    #[Test]
    public function renderersReceiveABadRequestHttpExceptionWrappingTheRequestException(): void
    {
        $seen = $this->renderedThrowable((new ServerRequest('GET', '/payload'))->withHeader('Host', 'bad host!'));

        self::assertInstanceOf(BadRequestHttpException::class, $seen);
        self::assertInstanceOf(SuspiciousOperationException::class, $seen->getPrevious());

        $seen = $this->renderedThrowable(new ServerRequest('POST', '/payload', ['Content-Type' => 'application/json'], '{'));

        self::assertInstanceOf(BadRequestHttpException::class, $seen);
        self::assertInstanceOf(JsonException::class, $seen->getPrevious());
    }

    #[Test]
    public function methodNotAllowedCarriesTheAllowHeader(): void
    {
        $request = (new ServerRequest('DELETE', '/payload'))->withHeader('Accept', 'application/json');

        $response = $this->handle($request);

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET, POST', $response->headers->get('Allow'));
        self::assertStringContainsString('method_not_allowed', $response->getContent() ?: '');
        self::assertStringContainsString('Method Not Allowed', $response->getContent() ?: '');
    }

    #[Test]
    public function routingFailuresReachRenderersAsSymfonyHttpExceptions(): void
    {
        $notFound = $this->renderedThrowable(new ServerRequest('GET', '/nope'));

        self::assertInstanceOf(NotFoundHttpException::class, $notFound);
        self::assertInstanceOf(ResourceNotFoundException::class, $notFound->getPrevious());

        $notAllowed = $this->renderedThrowable(new ServerRequest('DELETE', '/payload'));

        self::assertInstanceOf(MethodNotAllowedHttpException::class, $notAllowed);
        self::assertInstanceOf(MethodNotAllowedException::class, $notAllowed->getPrevious());
        self::assertSame(['Allow' => 'GET, POST'], $notAllowed->getHeaders());
    }

    #[Test]
    public function unknownRouteKeepsItsNotFoundBody(): void
    {
        $response = $this->handle((new ServerRequest('GET', '/nope'))->withHeader('Accept', 'application/json'));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('not_found', $response->getContent() ?: '');
        self::assertStringContainsString('Not Found', $response->getContent() ?: '');
    }

    private function handle(ServerRequestInterface $request): Response
    {
        $response = $this->kernel(null)->handle($request);

        return (new HttpFoundationFactory())->createResponse($response);
    }

    private function renderedThrowable(ServerRequestInterface $request): ?Throwable
    {
        $renderer = new class implements ExceptionRendererInterface {
            public ?Throwable $seen = null;

            public function render(Throwable $throwable, Request $request, int $statusCode, string $errorCode, string $message, bool $isJson): Response
            {
                $this->seen = $throwable;

                return new Response('', $statusCode);
            }
        };

        $this->kernel($renderer)->handle($request);

        return $renderer->seen;
    }

    /**
     * One record, the line of Symfony's error listener, below warning: a client
     * error is not an operational alarm and is logged in one place.
     */
    private function assertLoggedOnceBelowWarning(): void
    {
        self::assertCount(1, $this->logged);
        [$level, $message] = $this->logged[0];

        self::assertContains($level, ['debug', 'info', 'notice']);
        self::assertStringStartsWith('Uncaught PHP Exception', $message);
    }

    private function kernel(?ExceptionRendererInterface $renderer): KernelHarness
    {
        $logged = &$this->logged;
        $logger = new class($logged) extends AbstractLogger {
            /** @param list<array{string, string}> $logged */
            public function __construct(private array &$logged) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->logged[] = [(string) $level, (string) $message];
            }
        };

        $harness = KernelHarness::create()
            ->controller(KernelRequestErrorProbe::class)
            ->route('payload', '/payload', [KernelRequestErrorProbe::class, 'payload'], ['GET', 'POST'])
            ->logger($logger);

        if ($renderer instanceof ExceptionRendererInterface) {
            $harness->renderer($renderer);
        }

        return $harness;
    }
}

/**
 * @internal
 */
final class KernelRequestErrorProbe
{
    public function payload(Request $request): JsonResponse
    {
        return new JsonResponse($request->getPayload()->all());
    }
}
