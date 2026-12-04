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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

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
    public function serverErrorMiddagExceptionShowsGenericMessageAndLogsItWithoutDebug(): void
    {
        $logger = new RecordingLogger();
        $exception = new MiddagInfrastructureException('Payment gateway unreachable, try later');

        $json = (new DefaultExceptionRenderer(false, $logger))->render($exception, Request::create('/'), 500, ErrorEnvelope::SERVER_ERROR, $exception->getMessage(), true);
        $html = (new DefaultExceptionRenderer(false, $logger))->render($exception, Request::create('/'), 500, ErrorEnvelope::SERVER_ERROR, $exception->getMessage(), false);

        $body = json_decode((string) $json->getContent(), true);
        self::assertIsArray($body);
        self::assertSame('Server Error', $body['message']);
        self::assertArrayNotHasKey('debug', $body);
        self::assertSame('Server Error', $html->getContent());
        self::assertStringNotContainsString('gateway', $json->getContent() . $html->getContent());

        self::assertSame(['Unhandled exception rendered as {status}: {message}', 'Unhandled exception rendered as {status}: {message}'], $logger->messagesAtLevel('error'));
        self::assertSame('Payment gateway unreachable, try later', $logger->records[0]['context']['message']);
        self::assertSame($exception, $logger->records[0]['context']['exception']);
        self::assertSame(500, $logger->records[0]['context']['status']);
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
    public function clientErrorMiddagExceptionKeepsItsMessageAndIsNotLogged(): void
    {
        $logger = new RecordingLogger();

        $response = (new DefaultExceptionRenderer(false, $logger))->render(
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
        self::assertSame([], $logger->records);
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

        $response = (new DefaultExceptionRenderer(false, $logger))->render(
            new RuntimeException('boom'),
            Request::create('/'),
            500,
            'server_error',
            'Server Error',
            false,
        );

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
