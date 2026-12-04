<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Response;

use Middag\Framework\Exception\MiddagException;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\HttpKernel;
use Middag\Framework\Http\StandaloneKernel;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Throwable;

/**
 * Maps a throwable to an HTTP error response, the one mapping shared by
 * {@see HttpKernel} and {@see StandaloneKernel}.
 *
 * Typed MiddagExceptions map to their declared status (the message is shown
 * only below 500, as the renderer contract asks), HttpFoundation request
 * exceptions map to a 400 Bad Request, routing exceptions become a
 * NotFoundHttpException (404) or a MethodNotAllowedHttpException (405 with
 * Allow) as in Symfony's RouterListener, Symfony HTTP exceptions map to their
 * own status and headers (the message is shown only below 500; a server error
 * shows the status text), and anything else falls through to a 500. Every
 * response gets the machine code of its status from the one table of
 * {@see ErrorEnvelope::errorCode()}: a 5xx is `server_error`, whatever threw. Body construction, and the log line of a 5xx, belong to the
 * {@see ExceptionRendererInterface}.
 *
 * @internal
 */
final class ThrowableResponseMapper
{
    /**
     * PSR-7 request attribute through which {@see StandaloneKernel} hands
     * `$catch = false` to an inner {@see HttpKernel}; the kernel removes it
     * before matching, so it never reaches a handler.
     */
    public const string NO_CATCH_ATTRIBUTE = '_middag_no_catch';

    /**
     * Unwrap a Symfony Messenger wrapper (such as HandlerFailedException) down
     * to the exception the handler actually threw.
     *
     * The single dispatch bus wraps any handler exception, masking typed
     * framework exceptions (MiddagNotFoundException → 404,
     * MiddagValidationException → 422, …) behind a generic 500. Peeling it lets
     * a command handler throw the same typed exception a controller would and
     * get the same HTTP status. Recurses to survive nested buses.
     */
    public static function unwrap(Throwable $throwable): Throwable
    {
        while ($throwable instanceof WrappedExceptionsInterface) {
            $wrapped = $throwable->getWrappedExceptions();
            $inner = $wrapped === [] ? $throwable->getPrevious() : reset($wrapped);

            if (!$inner instanceof Throwable || $inner === $throwable) {
                break;
            }

            $throwable = $inner;
        }

        return $throwable;
    }

    /**
     * The exception Symfony lets escape when `$catch` is false: a request
     * exception becomes a BadRequestHttpException (as HttpKernel::handle()
     * converts it) and a routing exception the HTTP exception RouterListener
     * throws; anything else is returned as it is.
     */
    public static function escaping(Throwable $throwable): Throwable
    {
        return match (true) {
            $throwable instanceof RequestExceptionInterface => new BadRequestHttpException($throwable->getMessage(), $throwable),
            $throwable instanceof ResourceNotFoundException => new NotFoundHttpException('Route not found', $throwable),
            $throwable instanceof MethodNotAllowedException => new MethodNotAllowedHttpException($throwable->getAllowedMethods(), 'Method not allowed', $throwable),
            default => $throwable,
        };
    }

    /**
     * Determines if the client expects a JSON response.
     */
    public static function isJsonRequest(Request $request): bool
    {
        // Inertia visits are XHR and send Content-Type: application/json, but the
        // protocol forbids answering them with a bare JSON body — the client
        // hard-fails with "All Inertia requests must receive a valid Inertia
        // response" and the page dies. Errors must come back as 303-to-referer
        // with the messages flashed, which the kernel's validation response
        // already does on the non-JSON branch. So this check runs BEFORE the
        // XHR one.
        if ($request->headers->get('X-Inertia')) {
            return false;
        }

        if ($request->isXmlHttpRequest()) {
            return true;
        }

        return str_contains((string) $request->headers->get('Accept', ''), 'application/json');
    }

    /**
     * Map an already-unwrapped throwable to an HTTP response through the
     * renderer.
     */
    public static function map(Throwable $throwable, Request $request, bool $isJson, ExceptionRendererInterface $renderer): Response
    {
        if ($throwable instanceof MiddagException) {
            $status = $throwable->getStatusCode();
            $message = $status < Response::HTTP_INTERNAL_SERVER_ERROR
                ? $throwable->getMessage()
                : (Response::$statusTexts[$status] ?? 'Server Error');

            if (Response::HTTP_INTERNAL_SERVER_ERROR === $status) {
                $message = 'Server Error';
            }

            return $renderer->render($throwable, $request, $status, ErrorEnvelope::errorCode($status), $message, $isJson);
        }

        // A malformed request (untrusted or invalid Host, malformed JSON body,
        // invalid method override) is the client's fault: 400, as Symfony's
        // HttpKernel converts it to a BadRequestHttpException. The body carries
        // the status text, never the message, which may echo client input.
        if ($throwable instanceof RequestExceptionInterface) {
            $badRequest = self::escaping($throwable);

            return $renderer->render($badRequest, $request, Response::HTTP_BAD_REQUEST, ErrorEnvelope::errorCode(Response::HTTP_BAD_REQUEST), Response::$statusTexts[Response::HTTP_BAD_REQUEST], $isJson);
        }

        // Routing failures map as Symfony's RouterListener maps them, so the
        // HTTP exception branch below renders them and a 405 carries the Allow
        // header.
        $throwable = self::escaping($throwable);

        if ($throwable instanceof HttpExceptionInterface) {
            $status = $throwable->getStatusCode();
            $message = $status < Response::HTTP_INTERNAL_SERVER_ERROR && '' !== $throwable->getMessage()
                ? $throwable->getMessage()
                : (Response::$statusTexts[$status] ?? 'Error');
            $response = $renderer->render($throwable, $request, $status, ErrorEnvelope::errorCode($status), $message, $isJson);
            $response->headers->add($throwable->getHeaders());

            return $response;
        }

        return $renderer->render($throwable, $request, Response::HTTP_INTERNAL_SERVER_ERROR, ErrorEnvelope::SERVER_ERROR, 'Server Error', $isJson);
    }
}
