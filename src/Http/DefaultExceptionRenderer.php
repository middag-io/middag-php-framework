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

use Middag\Framework\Exception\ErrorCode;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\Response\ErrorEnvelope;
use Middag\Framework\Http\Validation\ValidationErrorBag;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Throwable;

/**
 * Default OSS exception renderer.
 *
 * Emits `application/problem+json` (RFC 9457) when the request's `Accept`
 * lists it, a JSON envelope (`{success, error, message}`) for API/XHR clients
 * and a minimal HTML page for browsers; when debug is on it adds a debug
 * payload to the JSON envelope and renders the full {@see DebugExceptionRenderer}
 * page, both for 5xx errors only. A 4xx response never carries debug detail.
 * An Inertia visit never gets JSON.
 *
 * The problem body is `type` (`urn:middag:error:<code>`), `title` (the status
 * text), `status`, `detail` (the message the caller passed), `code` (an
 * extension member) and, on a 422, `violations`: `{propertyPath, title}`
 * entries in the shape of Symfony's `ConstraintViolationListNormalizer`.
 *
 * Without debug a 5xx response carries only a generic message (the status text,
 * `Server Error` for a 500), whatever message the caller passed. The renderer
 * never logs: `ErrorListener` writes the one log line of a failure. A 4xx
 * response keeps the caller's client-facing message.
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
    /** The media type of an RFC 9457 problem body. */
    public const string PROBLEM_JSON = 'application/problem+json';

    private ValidationErrorSerializer $serializer;

    private ViolationKeyMap $keyMap;

    /**
     * @param null|bool            $debug  the host's debug decision; only `true` turns
     *                                     debug on, `null` means off
     * @param null|ViolationKeyMap $keyMap the container's key map (the kernel
     *                                     wires it); `null` uses the default map
     */
    public function __construct(
        private ?bool $debug = null,
        ?ValidationErrorSerializer $serializer = null,
        ?ViolationKeyMap $keyMap = null,
    ) {
        $this->serializer = $serializer ?? ValidationErrorSerializer::standalone();
        $this->keyMap = $keyMap ?? new ViolationKeyMap();
    }

    /**
     * Whether the client asks for `application/problem+json`: an Inertia visit
     * never does, any other request does when its `Accept` lists the type.
     */
    public static function wantsProblem(Request $request): bool
    {
        return !$request->headers->has('X-Inertia')
            && in_array(self::PROBLEM_JSON, $request->getAcceptableContentTypes(), true);
    }

    public function render(
        Throwable $throwable,
        Request $request,
        int $statusCode,
        string $errorCode,
        string $message,
        bool $isJson,
    ): Response {
        if ($statusCode >= Response::HTTP_INTERNAL_SERVER_ERROR && !$this->debugEnabled()) {
            $message = $this->genericServerMessage($statusCode);
        }

        if (self::wantsProblem($request)) {
            return $this->renderProblem($throwable, $statusCode, $errorCode, $message);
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
        $body = ErrorEnvelope::body($errorCode, $message);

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
     * The RFC 9457 body. A 5xx carries no class, file or trace (`detail` is the
     * generic message) unless the host passed debug `true`, and then only the
     * envelope's `debug` member would; the problem body never adds one.
     */
    private function renderProblem(Throwable $throwable, int $statusCode, string $errorCode, string $message): JsonResponse
    {
        $body = [
            'type' => ErrorCode::problemType($errorCode),
            'title' => Response::$statusTexts[$statusCode] ?? 'Error',
            'status' => $statusCode,
            'detail' => $message,
            'code' => $errorCode,
        ];

        if (Response::HTTP_UNPROCESSABLE_ENTITY === $statusCode) {
            $body['violations'] = $this->violations($throwable);
        }

        $response = new JsonResponse($body, $statusCode);
        $response->headers->set('Content-Type', self::PROBLEM_JSON);

        return $response;
    }

    /**
     * @return list<array{propertyPath: string, title: string}>
     */
    private function violations(Throwable $throwable): array
    {
        $violations = [];

        if ($throwable instanceof MiddagValidationException) {
            foreach ($this->serializer->serialize($throwable->errors()) as $field => $entry) {
                foreach ($this->titles($entry) as $title) {
                    $violations[] = ['propertyPath' => (string) $field, 'title' => $title];
                }
            }

            return $violations;
        }

        for ($current = $throwable; $current instanceof Throwable; $current = $current->getPrevious()) {
            if ($current instanceof ValidationFailedException) {
                // Never the raw message: Symfony renders it from the posted
                // value. The bag renders the masked template, as the listener
                // does for the violations it converts. The path stays Symfony's
                // raw one (FW-010, the ConstraintViolationListNormalizer shape).
                // The key comes from the container's key map, so a host map
                // picks the translation the serializer looks up.
                $bag = new ValidationErrorBag($this->keyMap);

                foreach ($current->getViolations() as $violation) {
                    foreach ($this->serializer->serialize(['_' => $bag->messageFor($violation)]) as $entry) {
                        foreach ($this->titles($entry) as $title) {
                            $violations[] = ['propertyPath' => $violation->getPropertyPath(), 'title' => $title];
                        }
                    }
                }

                break;
            }
        }

        return $violations;
    }

    /**
     * Flatten one serialized field entry (a string, a `{message, ...}` map or a
     * list of either) to its message strings.
     *
     * @return list<string>
     */
    private function titles(mixed $entry): array
    {
        if (is_string($entry)) {
            return [$entry];
        }

        if (!is_array($entry)) {
            return [];
        }

        if (isset($entry['message']) && is_string($entry['message'])) {
            return [$entry['message']];
        }

        $titles = [];

        foreach ($entry as $item) {
            array_push($titles, ...$this->titles($item));
        }

        return $titles;
    }
}
