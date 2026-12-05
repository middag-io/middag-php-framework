<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Controller;

use Middag\Framework\Exception\ErrorCode;
use Middag\Framework\Http\EventListener\DebugMarkListener;
use Middag\Framework\Http\Response\ErrorEnvelope;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The JSON API response helpers, for a controller that extends
 * {@see AbstractController}.
 *
 * {@see AbstractApiController} uses it; a host adapter whose API base cannot
 * extend {@see AbstractApiController} (it already extends the host page base)
 * uses it too, so both bases answer with the same envelope.
 *
 * Errors flow through {@see self::errorResponse()}. The status helpers,
 * {@see self::created()} (201), {@see self::noContent()} (204),
 * {@see self::notFound()} (404), {@see self::forbidden()} (403) and
 * {@see self::unauthorized()} (401), return the matching response: 204 has an
 * empty body, 201 goes through the class's `jsonResponse()`, the others carry
 * the error envelope.
 *
 * @api
 */
trait ApiResponses
{
    /**
     * Send the JSON error envelope: `{ success: false, error, message }`.
     *
     * The same envelope the kernel's exception renderer writes: `error` is the
     * machine code of `$status`, from the table of
     * {@see ErrorCode::resolve()}. `$debug` is attached under `debug` only for
     * a 5xx answered while the kernel runs with debug on (the host passed
     * `kernel.debug` is true, see {@see DebugMarkListener}); otherwise it is dropped, as the
     * exception renderer drops its own debug detail.
     */
    protected function errorResponse(string $message, int $status = Response::HTTP_BAD_REQUEST, mixed $debug = null): JsonResponse
    {
        $data = ErrorEnvelope::body(ErrorCode::resolve($status), $message);

        if ($debug !== null && $status >= Response::HTTP_INTERNAL_SERVER_ERROR && ErrorEnvelope::debugEnabled($this->request)) {
            $data['debug'] = $debug;
        }

        return new JsonResponse($data, $status);
    }

    /**
     * 201 Created, with `$data` through the class's `jsonResponse()`.
     */
    protected function created(mixed $data = []): JsonResponse
    {
        return $this->jsonResponse($data, Response::HTTP_CREATED);
    }

    /**
     * 204 No Content.
     */
    protected function noContent(): Response
    {
        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * 404 Not Found.
     */
    protected function notFound(string $message = 'Resource not found'): JsonResponse
    {
        return $this->errorResponse($message, Response::HTTP_NOT_FOUND);
    }

    /**
     * 403 Forbidden.
     */
    protected function forbidden(string $message = 'Access denied'): JsonResponse
    {
        return $this->errorResponse($message, Response::HTTP_FORBIDDEN);
    }

    /**
     * 401 Unauthorized.
     */
    protected function unauthorized(string $message = 'Unauthorized'): JsonResponse
    {
        return $this->errorResponse($message, Response::HTTP_UNAUTHORIZED);
    }

    /**
     * Return a JSON response; {@see AbstractController::jsonResponse()} or the
     * subclass's envelope override.
     */
    abstract protected function jsonResponse(mixed $data, int $status = Response::HTTP_OK): JsonResponse;
}
