<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\EventListener;

use Middag\Framework\Exception\MiddagException;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\DefaultExceptionRenderer;
use Middag\Framework\Http\Request\ExpectsJson;
use Middag\Framework\Http\Response\ErrorEnvelope;
use Middag\Framework\Http\Security\RefererTarget;
use Middag\Framework\Http\Session\FlashedErrors;
use Middag\Framework\Http\ValidationErrorSerializer;
use Middag\Framework\Translation\FallbackTranslator;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Throwable;

/**
 * Renders the response of a failure on `kernel.exception` (priority -64):
 * after the error listener has converted and logged the throwable (priority 0),
 * before its no-op controller step (priority -128). It is the only place that
 * maps a throwable to a response, and it never logs: the error listener writes
 * the one log line.
 *
 * What it does:
 *
 * 1. Returns at once when the event already has a response.
 * 2. Reads the status and the headers from the event's throwable when it is an
 *    {@see HttpExceptionInterface}; any other throwable is a 500, and a status
 *    below 400 counts as 500, so a misdeclared exception never produces a
 *    success response.
 * 3. Resolves the origin: when the error listener wrapped a throwable in an
 *    `HttpException`, the class a host cares about is in `getPrevious()`. Routing
 *    and request failures stay as the HTTP exception.
 * 4. Answers with, in this order: the validation answer for a
 *    {@see MiddagValidationException} (a 303 to the referer with the errors
 *    flashed for a browser whose request has a session, else a 422 envelope with
 *    `errors`; a client that asks for problem details gets the renderer's
 *    answer instead), or the {@see ExceptionRendererInterface}. The default
 *    renderer emits the JSON envelope, `application/problem+json` (RFC 9457)
 *    when the request's `Accept` lists it, or a minimal page, so a host
 *    renderer that extends it, or replaces it, sees every failure.
 * 5. Adds the headers that belong to the failure (`Allow`, `WWW-Authenticate`).
 *
 * The body of a 5xx carries the status text only, never the message, the class
 * or the trace, unless the host passed debug `true`. Below 500 the message is
 * shown only when the origin is a {@see MiddagException} or an `HttpException`
 * thrown on purpose (no previous): any other message may echo client input or a
 * driver error. A renderer that throws is answered with a bare 500.
 *
 * @api
 */
final readonly class ExceptionRenderListener
{
    private ValidationErrorSerializer $serializer;

    /**
     * @param bool   $debug     the host's debug decision; only `true` counts
     * @param string $errorsKey the session key of the flashed validation errors (a composition option)
     */
    public function __construct(
        private ExceptionRendererInterface $renderer,
        private bool $debug = false,
        ?ValidationErrorSerializer $serializer = null,
        private string $errorsKey = FlashedErrors::DEFAULT_KEY,
    ) {
        $this->serializer = $serializer ?? new ValidationErrorSerializer(new FallbackTranslator());
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: -64)]
    public function __invoke(ExceptionEvent $event): void
    {
        if ($event->hasResponse()) {
            return;
        }

        $throwable = $event->getThrowable();
        $request = $event->getRequest();

        [$status, $headers] = $this->statusAndHeaders($throwable);
        $origin = $this->origin($throwable);
        $code = $this->errorCode($status, $origin);
        $message = $this->message($status, $origin, $request);

        try {
            $response = $this->respond($request, $origin, $status, $code, $message);
        } catch (Throwable) {
            $response = new Response('Server Error', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $response->headers->add($headers);
        $event->setResponse($response);
    }

    private function respond(Request $request, Throwable $origin, int $status, string $code, string $message): Response
    {
        if ($origin instanceof MiddagValidationException && !DefaultExceptionRenderer::wantsProblem($request)) {
            return $this->validationResponse($origin, $request, $status);
        }

        return $this->renderer->render($origin, $request, $status, $code, $message, ExpectsJson::check($request));
    }

    /**
     * @return array{0: int, 1: array<string, list<null|string>|string>}
     */
    private function statusAndHeaders(Throwable $throwable): array
    {
        if (!$throwable instanceof HttpExceptionInterface) {
            return [Response::HTTP_INTERNAL_SERVER_ERROR, []];
        }

        $status = $throwable->getStatusCode();

        return [$status < Response::HTTP_BAD_REQUEST ? Response::HTTP_INTERNAL_SERVER_ERROR : $status, $throwable->getHeaders()];
    }

    /**
     * The class a host cares about: the throwable itself, unless it is an
     * `HttpException` that wraps a domain throwable, which is followed through
     * `getPrevious()`. Routing and request failures stay as they are.
     */
    private function origin(Throwable $throwable): Throwable
    {
        $origin = $throwable;

        while ($origin instanceof HttpException) {
            $previous = $origin->getPrevious();

            if (!$previous instanceof Throwable
                || $previous instanceof RequestExceptionInterface
                || $previous instanceof ResourceNotFoundException
                || $previous instanceof MethodNotAllowedException) {
                break;
            }

            $origin = $previous;
        }

        return $origin;
    }

    /**
     * The `error` code of the one table: a 5xx is always `server_error`; on a
     * 4xx a class that declares a well-formed code through `getErrorCode()` wins,
     * else the status row.
     */
    private function errorCode(int $status, Throwable $origin): string
    {
        if ($status < Response::HTTP_INTERNAL_SERVER_ERROR && is_callable([$origin, 'getErrorCode'])) {
            $declared = $origin->getErrorCode();

            if (is_string($declared) && 1 === preg_match('/^[a-z][a-z0-9_]*$/', $declared)) {
                return $declared;
            }
        }

        return ErrorEnvelope::errorCode($status);
    }

    private function message(int $status, Throwable $origin, Request $request): string
    {
        if ($this->debug && $status >= Response::HTTP_INTERNAL_SERVER_ERROR) {
            return $origin->getMessage();
        }

        $text = Response::HTTP_INTERNAL_SERVER_ERROR === $status ? 'Server Error' : (Response::$statusTexts[$status] ?? 'Error');

        if ($status >= Response::HTTP_INTERNAL_SERVER_ERROR) {
            return $text;
        }

        $onPurpose = $origin instanceof MiddagException
            || ($origin instanceof HttpException && !$origin->getPrevious() instanceof Throwable && !$this->noControllerForThePath($origin, $request));

        return $onPurpose && '' !== $origin->getMessage() ? $origin->getMessage() : $text;
    }

    /**
     * The one kernel-raised 404 whose text the client does not get: Symfony's
     * `HttpKernel` throws "Unable to find the controller for path" for a
     * request with no `_controller`. That text describes framework internals,
     * so the client gets the status text and the text stays in the log, as for
     * the router's own 404 and 405. Any other `HttpException` with no previous
     * was thrown on purpose (by an action, or by a value resolver such as the
     * 404 of `#[MapQueryParameter]`) and keeps its message.
     */
    private function noControllerForThePath(Throwable $throwable, Request $request): bool
    {
        return $throwable instanceof NotFoundHttpException && !$request->attributes->has('_controller');
    }

    /**
     * The validation answer: a browser whose request has a session gets the errors
     * flashed and a 303 back to the referer, under the same-origin rule of
     * `redirectBack()` (the post-redirect-get loop an
     * Inertia form reads as `useForm().errors`); every other client gets the
     * 422 envelope with the field-level `errors` map.
     */
    private function validationResponse(MiddagValidationException $exception, Request $request, int $status): Response
    {
        $header = $request->headers->get('X-Inertia-Error-Bag');
        $errorBag = is_string($header) && '' !== $header ? $header : null;

        if ($request->hasSession() && !ExpectsJson::check($request)) {
            $session = $request->getSession();
            (new FlashedErrors($session, $this->errorsKey))->flash($this->serializer->formErrors($exception->errors()), $errorBag);

            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('error', $exception->getMessage());
            }

            return new RedirectResponse(RefererTarget::resolve($request), Response::HTTP_SEE_OTHER);
        }

        $errors = $this->serializer->serialize($exception->errors());

        return new JsonResponse(
            ErrorEnvelope::body(ErrorEnvelope::VALIDATION_FAILED, $exception->getMessage())
            + ['errors' => null !== $errorBag ? [$errorBag => $errors] : $errors],
            $status,
        );
    }
}
