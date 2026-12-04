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

use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Exception\MiddagNotFoundException;
use Middag\Framework\Http\DefaultExceptionRenderer;
use Middag\Framework\Http\Response\ErrorEnvelope;
use Middag\Framework\Tests\Bus\Command\Fixture\RecordingLogger;
use Middag\Framework\Tests\Http\Support\ContainerKernel;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Throwable;

/**
 * @internal
 */
#[CoversClass(DefaultExceptionRenderer::class)]
final class DefaultExceptionRendererTest extends TestCase
{
    #[Test]
    public function jsonEnvelopeForApiClientOmitsDebugWhenOff(): void
    {
        $response = (new DefaultExceptionRenderer(false))->render(
            new RuntimeException('boom'),
            Request::create('/'),
            404,
            'not_found',
            'Route not found',
            true,
        );

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(404, $response->getStatusCode());

        $body = json_decode((string) $response->getContent(), true);
        self::assertIsArray($body);
        self::assertSame(['success' => false, 'error' => 'not_found', 'message' => 'Route not found'], $body);
        self::assertArrayNotHasKey('debug', $body);
    }

    #[Test]
    public function htmlPageForBrowserClientIsPlainMessage(): void
    {
        $response = (new DefaultExceptionRenderer(false))->render(
            new RuntimeException('boom'),
            Request::create('/'),
            404,
            'not_found',
            'Route not found',
            false,
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('Route not found', $response->getContent());
    }

    #[Test]
    public function htmlPageEscapesTheMessageAndDeclaresHtml(): void
    {
        $response = (new DefaultExceptionRenderer(false))->render(
            new RuntimeException('ignored'),
            Request::create('/'),
            404,
            'not_found',
            'No item <script>alert(1)</script> "x"',
            false,
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('text/html; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertStringNotContainsString('<script>', (string) $response->getContent());
        self::assertSame('No item &lt;script&gt;alert(1)&lt;/script&gt; &quot;x&quot;', $response->getContent());
    }

    #[Test]
    public function serverErrorHtmlStaysOpaqueWithoutDebug(): void
    {
        $response = (new DefaultExceptionRenderer(false))->render(
            new RuntimeException('secret detail'),
            Request::create('/'),
            500,
            'server_error',
            'Server Error',
            false,
        );

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('Server Error', $response->getContent());
        self::assertStringNotContainsString('secret detail', (string) $response->getContent());
    }

    #[Test]
    public function debugRendersFullPageForServerError(): void
    {
        $response = (new DefaultExceptionRenderer(true))->render(
            new RuntimeException('boom detail'),
            Request::create('/'),
            500,
            'server_error',
            'Server Error',
            false,
        );

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('RuntimeException', (string) $response->getContent());
        self::assertStringContainsString('boom detail', (string) $response->getContent());
        self::assertStringContainsString('Stack', (string) $response->getContent());
    }

    #[Test]
    public function debugEnrichesJsonWithExceptionDetail(): void
    {
        $response = (new DefaultExceptionRenderer(true))->render(
            new RuntimeException('boom detail'),
            Request::create('/'),
            500,
            'server_error',
            'Server Error',
            true,
        );

        $body = json_decode((string) $response->getContent(), true);
        self::assertIsArray($body);
        self::assertArrayHasKey('debug', $body);

        $debug = $body['debug'];
        self::assertIsArray($debug);
        self::assertSame('boom detail', $debug['message']);
        self::assertSame(RuntimeException::class, $debug['exception']);
    }

    #[Test]
    public function serverErrorMiddagExceptionShowsGenericMessageWithoutDebug(): void
    {
        $exception = new MiddagInfrastructureException('Payment gateway unreachable, try later');

        $json = (new DefaultExceptionRenderer(false))->render($exception, Request::create('/'), 500, ErrorEnvelope::SERVER_ERROR, $exception->getMessage(), true);
        $html = (new DefaultExceptionRenderer(false))->render($exception, Request::create('/'), 500, ErrorEnvelope::SERVER_ERROR, $exception->getMessage(), false);

        $body = json_decode((string) $json->getContent(), true);
        self::assertIsArray($body);
        self::assertSame('Server Error', $body['message']);
        self::assertArrayNotHasKey('debug', $body);
        self::assertSame('Server Error', $html->getContent());
        self::assertStringNotContainsString('gateway', $json->getContent() . $html->getContent());
    }

    /**
     * The renderer never logs (FW-010, Log): the one line of a failure is the
     * one `ErrorListener` writes. Through the kernel a server error leaves one
     * record, so the renderer added none.
     */
    #[Test]
    public function noLogLine(): void
    {
        $logger = new RecordingLogger();

        $response = $this->failThroughTheKernel(new MiddagInfrastructureException('Payment gateway unreachable'), $logger);

        self::assertSame(500, $response->getStatusCode());
        self::assertCount(1, $logger->records);
        self::assertStringStartsWith('Uncaught PHP Exception', $logger->records[0]['message']);
    }

    #[Test]
    public function otherServerErrorStatusShowsItsStatusTextWithoutDebug(): void
    {
        $response = (new DefaultExceptionRenderer(false))->render(
            new MiddagInfrastructureException('db host 10.0.0.5 down'),
            Request::create('/'),
            503,
            ErrorEnvelope::SERVER_ERROR,
            'db host 10.0.0.5 down',
            false,
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('Service Unavailable', $response->getContent());
    }

    #[Test]
    public function clientErrorMiddagExceptionKeepsItsMessage(): void
    {
        $response = (new DefaultExceptionRenderer(false))->render(
            new MiddagNotFoundException('Course 42 not found'),
            Request::create('/'),
            404,
            ErrorEnvelope::NOT_FOUND,
            'Course 42 not found',
            true,
        );

        $body = json_decode((string) $response->getContent(), true);
        self::assertIsArray($body);
        self::assertSame('Course 42 not found', $body['message']);
    }

    /**
     * FW-010, Log: a refusal logs below `error`, so a 400 leaves no record at
     * `warning` or above (the mapping default for a `BadRequestHttpException`
     * is `info`). A `MiddagException` below 500 is not asserted here: the
     * exception family declares no `#[WithLogLevel]` yet.
     */
    #[Test]
    public function clientErrorLeavesNoLogRecordAtWarningOrAbove(): void
    {
        $logger = new RecordingLogger();

        $response = $this->failThroughTheKernel(new BadRequestHttpException('Malformed request'), $logger);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([], array_values(array_filter(
            $logger->records,
            static fn (array $record): bool => in_array($record['level'], ['warning', 'error', 'critical', 'alert', 'emergency'], true),
        )));
    }

    #[Test]
    public function throwingLoggerDoesNotReplaceTheResponse(): void
    {
        $logger = new class extends AbstractLogger {
            public function log($level, string|Stringable $message, array $context = []): void
            {
                throw new RuntimeException('log sink down');
            }
        };

        $response = $this->failThroughTheKernel(new RuntimeException('boom'), $logger);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('Server Error', $response->getContent());
    }

    #[Test]
    public function hostDebugTrueShowsDetailAndTheCallerMessage(): void
    {
        $response = (new DefaultExceptionRenderer(true))->render(
            new MiddagInfrastructureException('Payment gateway unreachable'),
            Request::create('/'),
            500,
            ErrorEnvelope::SERVER_ERROR,
            'Payment gateway unreachable',
            true,
        );

        $body = json_decode((string) $response->getContent(), true);
        self::assertIsArray($body);
        self::assertSame('Payment gateway unreachable', $body['message']);
        self::assertArrayHasKey('debug', $body);
    }

    #[Test]
    public function hostDebugFalseOverridesAppDebug(): void
    {
        $body = $this->withAppDebug('1', fn (): Response => (new DefaultExceptionRenderer(false))->render(
            new RuntimeException('secret detail'),
            Request::create('/'),
            500,
            'server_error',
            'Server Error',
            true,
        ));

        self::assertSame('Server Error', $body['message']);
        self::assertArrayNotHasKey('debug', $body);
    }

    #[Test]
    public function hostDebugNullIgnoresAppDebug(): void
    {
        $body = $this->withAppDebug('1', fn (): Response => (new DefaultExceptionRenderer())->render(
            new RuntimeException('secret detail'),
            Request::create('/'),
            500,
            'server_error',
            'Server Error',
            true,
        ));

        self::assertSame('Server Error', $body['message']);
        self::assertArrayNotHasKey('debug', $body);
    }

    #[Test]
    #[RunInSeparateProcess]
    public function hostDebugNullIgnoresMiddagDebugConstant(): void
    {
        unset($_ENV['APP_DEBUG']);
        define('MIDDAG_DEBUG', true);

        $render = static fn (?bool $debug): Response => (new DefaultExceptionRenderer($debug))->render(
            new RuntimeException('secret detail'),
            Request::create('/'),
            500,
            'server_error',
            'Server Error',
            false,
        );

        self::assertSame('Server Error', $render(false)->getContent());
        self::assertSame('Server Error', $render(null)->getContent());
    }

    #[Test]
    public function clientErrorJsonHasNoDebugEvenWithHostDebugTrue(): void
    {
        $response = (new DefaultExceptionRenderer(true))->render(
            new MiddagNotFoundException('Course 42 not found'),
            Request::create('/'),
            404,
            'not_found',
            'Course 42 not found',
            true,
        );

        $body = json_decode((string) $response->getContent(), true);
        self::assertIsArray($body);
        self::assertSame('Course 42 not found', $body['message']);
        self::assertArrayNotHasKey('debug', $body);
    }

    /**
     * A request that throws, through the framework kernel with the default
     * renderer, the error listener and `$logger` as the host's PSR-3 logger.
     */
    private function failThroughTheKernel(Throwable $throwable, LoggerInterface $logger): Response
    {
        $routes = new RouteCollection();
        $routes->add('boom', new Route('/boom', ['_controller' => static function () use ($throwable): never {
            throw $throwable;
        }]));

        $response = ContainerKernel::build($routes, instances: [LoggerInterface::class => $logger])
            ->handle(new ServerRequest('GET', '/boom'));

        return new Response((string) $response->getBody(), $response->getStatusCode());
    }

    /**
     * Render with `$_ENV['APP_DEBUG']` set (or unset for null) and decode the JSON body.
     *
     * @param callable(): Response $render
     *
     * @return array<string, mixed>
     */
    private function withAppDebug(?string $value, callable $render): array
    {
        $previous = $_ENV['APP_DEBUG'] ?? null;

        if ($value === null) {
            unset($_ENV['APP_DEBUG']);
        } else {
            $_ENV['APP_DEBUG'] = $value;
        }

        try {
            $response = $render();
        } finally {
            if ($previous === null) {
                unset($_ENV['APP_DEBUG']);
            } else {
                $_ENV['APP_DEBUG'] = $previous;
            }
        }

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $body;
    }
}
