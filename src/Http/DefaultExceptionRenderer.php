<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http;

use Middag\Framework\Exception\MiddagException;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Default OSS exception renderer.
 *
 * Emits a JSON envelope (`{success, error, message}`) for API/XHR clients and a
 * minimal HTML page for browsers; when debug is on it adds a debug payload to
 * the JSON and renders the full {@see DebugExceptionRenderer} page, both for
 * 5xx errors only. A 4xx response never carries debug detail.
 *
 * Without debug a 5xx response carries only a generic message (the status text,
 * `Server Error` for a 500), whatever message the caller passed: the exception
 * message, even a {@see MiddagException} written for users, goes to the logger
 * at `error` level instead. A 4xx response keeps the caller's client-facing
 * message.
 *
 * Debug comes from the host and is on only when the host passes `true`.
 * `null` (the default) means off, like `false`: the environment
 * (`APP_DEBUG`, `MIDDAG_DEBUG`) is never read.
 *
 * Adapters either implement {@see ExceptionRendererInterface} directly or extend
 * this class and override {@see self::renderHtmlPage()} to wrap the host layout.
 *
 * @api
 */
readonly class DefaultExceptionRenderer implements ExceptionRendererInterface
{
    /**
     * @param null|bool       $debug  the host's debug decision; only `true` turns
     *                                debug on, `null` means off
     * @param LoggerInterface $logger receives every 5xx exception at `error` level
     */
    public function __construct(
        private ?bool $debug = null,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    public function render(
        Throwable $throwable,
        Request $request,
        int $statusCode,
        string $errorCode,
        string $message,
        bool $isJson,
    ): Response {
        if ($statusCode >= Response::HTTP_INTERNAL_SERVER_ERROR) {
            $this->logServerError($throwable, $statusCode);

            if (!$this->debugEnabled()) {
                $message = $this->genericServerMessage($statusCode);
            }
        }

        if ($isJson) {
            return $this->renderJson($throwable, $statusCode, $errorCode, $message);
        }

        if ($this->debugEnabled() && $statusCode >= Response::HTTP_INTERNAL_SERVER_ERROR) {
            return new Response(
                DebugExceptionRenderer::html($throwable),
                $statusCode,
                ['Content-Type' => 'text/html; charset=UTF-8'],
            );
        }

        return $this->renderHtmlPage($throwable, $statusCode, $message);
    }

    /**
     * Render the minimal HTML error page for a browser client.
     *
     * Override point for adapters that extend this renderer to wrap the host
     * layout (themed error pages) while keeping the JSON and debug paths intact.
     * The message is HTML-escaped: it may carry request data.
     */
    protected function renderHtmlPage(Throwable $throwable, int $statusCode, string $message): Response
    {
        return new Response(
            htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $statusCode,
            ['Content-Type' => 'text/html; charset=UTF-8'],
        );
    }

    /**
     * Build the JSON error envelope, enriched with debug detail for a 5xx
     * when debug is on.
     */
    private function renderJson(Throwable $throwable, int $statusCode, string $errorCode, string $message): JsonResponse
    {
        $body = [
            'success' => false,
            'error' => $errorCode,
            'message' => $message,
        ];

        if ($this->debugEnabled() && $statusCode >= Response::HTTP_INTERNAL_SERVER_ERROR) {
            $body['debug'] = [
                'message' => $throwable->getMessage(),
                'exception' => $throwable::class,
                'file' => $throwable->getFile() . ':' . $throwable->getLine(),
                'trace' => $throwable->getTraceAsString(),
            ];
        }

        return new JsonResponse($body, $statusCode);
    }

    /**
     * Whether debug output is enabled: only when the host passed `true`.
     */
    private function debugEnabled(): bool
    {
        return $this->debug === true;
    }

    /**
     * The client-safe text for a server error: `Server Error` for a 500, the
     * status text for any other 5xx.
     */
    private function genericServerMessage(int $statusCode): string
    {
        if ($statusCode === Response::HTTP_INTERNAL_SERVER_ERROR) {
            return 'Server Error';
        }

        return Response::$statusTexts[$statusCode] ?? 'Server Error';
    }

    /**
     * Log a server error. A failing logger never replaces the error response.
     */
    private function logServerError(Throwable $throwable, int $statusCode): void
    {
        try {
            // A fixed template: the exception message goes to the context, so a
            // "{placeholder}" inside it is never interpolated by the logger.
            $this->logger->error('Unhandled exception rendered as {status}: {message}', [
                'exception' => $throwable,
                'status' => $statusCode,
                'message' => $throwable->getMessage(),
            ]);
        } catch (Throwable) {
            // The response matters more than the log line.
        }
    }
}
