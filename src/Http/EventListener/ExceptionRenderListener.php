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
use Middag\Framework\Http\Response\ErrorEnvelope;
use Middag\Framework\Http\Session\FlashBag;
use Middag\Framework\Http\ValidationErrorSerializer;
use Middag\Framework\Translation\FallbackTranslator;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Validator\Exception\ValidationFailedException;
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
 *    flashed for a browser with a flash store, else a 422 envelope with
 *    `errors`), `application/problem+json` (RFC 9457) when the request's
 *    `Accept` lists it, or the host's {@see ExceptionRendererInterface}.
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
    private const string PROBLEM_JSON = 'application/problem+json';

    private const string PROBLEM_TYPE_PREFIX = 'urn:middag:error:';

    private ValidationErrorSerializer $serializer;

    /**
     * @param bool $debug the host's debug decision; only `true` counts
     */
    public function __construct(
        private ExceptionRendererInterface $renderer,
        private bool $debug = false,
        ?ValidationErrorSerializer $serializer = null,
        private ?FlashBag $flash = null,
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
        $message = $this->message($status, $origin);

        try {
            $response = $this->respond($request, $throwable, $origin, $status, $code, $message);
        } catch (Throwable) {
            $response = new Response('Server Error', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $response->headers->add($headers);
        $event->setResponse($response);
    }

    private function respond(Request $request, Throwable $throwable, Throwable $origin, int $status, string $code, string $message): Response
    {
        $inertia = $request->headers->has('X-Inertia');

        if ($origin instanceof MiddagValidationException && !$this->wantsProblem($request)) {
            return $this->validationResponse($origin, $request, $status);
        }

        if ($this->wantsProblem($request)) {
            return $this->problemResponse($throwable, $origin, $status, $code, $message);
        }

        return $this->renderer->render($origin, $request, $status, $code, $message, !$inertia && $this->expectsJson($request));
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

    private function message(int $status, Throwable $origin): string
    {
        if ($this->debug && $status >= Response::HTTP_INTERNAL_SERVER_ERROR) {
            return $origin->getMessage();
        }

        $text = Response::HTTP_INTERNAL_SERVER_ERROR === $status ? 'Server Error' : (Response::$statusTexts[$status] ?? 'Error');

        if ($status >= Response::HTTP_INTERNAL_SERVER_ERROR) {
            return $text;
        }

        $onPurpose = $origin instanceof MiddagException
            || ($origin instanceof HttpException && !$origin->getPrevious() instanceof Throwable);

        return $onPurpose && '' !== $origin->getMessage() ? $origin->getMessage() : $text;
    }

    /**
     * Whether the client expects JSON: an Inertia visit never does; any other
     * request does when it is XHR, prefers the json format, or the route's
     * `_format` default is json.
     */
    private function expectsJson(Request $request): bool
    {
        if ($request->headers->has('X-Inertia')) {
            return false;
        }

        return $request->isXmlHttpRequest()
            || 'json' === $request->getPreferredFormat(null)
            || 'json' === $request->attributes->get('_format');
    }

    private function wantsProblem(Request $request): bool
    {
        return !$request->headers->has('X-Inertia')
            && in_array(self::PROBLEM_JSON, $request->getAcceptableContentTypes(), true);
    }

    /**
     * RFC 9457 body: `type` (`urn:middag:error:<code>`), `title` (the status
     * text), `status`, `detail` (the message rule), `code` (an extension member)
     * and, on a 422, `violations` in the shape of Symfony's violation list
     * normalizer.
     */
    private function problemResponse(Throwable $throwable, Throwable $origin, int $status, string $code, string $message): JsonResponse
    {
        $body = [
            'type' => self::PROBLEM_TYPE_PREFIX . $code,
            'title' => Response::$statusTexts[$status] ?? 'Error',
            'status' => $status,
            'detail' => $message,
            'code' => $code,
        ];

        if (Response::HTTP_UNPROCESSABLE_ENTITY === $status) {
            $body['violations'] = $this->violations($throwable, $origin);
        }

        $response = new JsonResponse($body, $status);
        $response->headers->set('Content-Type', self::PROBLEM_JSON);

        return $response;
    }

    /**
     * @return list<array{propertyPath: string, title: string}>
     */
    private function violations(Throwable $throwable, Throwable $origin): array
    {
        $violations = [];

        if ($origin instanceof MiddagValidationException) {
            foreach ($this->serializer->serialize($origin->errors()) as $field => $entry) {
                foreach ($this->titles($entry) as $title) {
                    $violations[] = ['propertyPath' => (string) $field, 'title' => $title];
                }
            }

            return $violations;
        }

        for ($current = $throwable; $current instanceof Throwable; $current = $current->getPrevious()) {
            if ($current instanceof ValidationFailedException) {
                foreach ($current->getViolations() as $violation) {
                    $violations[] = ['propertyPath' => $violation->getPropertyPath(), 'title' => (string) $violation->getMessage()];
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

    /**
     * The validation answer: a browser with a flash store gets the errors
     * flashed and a 303 back to the referer (the post-redirect-get loop an
     * Inertia form reads as `useForm().errors`); every other client gets the
     * 422 envelope with the field-level `errors` map.
     */
    private function validationResponse(MiddagValidationException $exception, Request $request, int $status): Response
    {
        $header = $request->headers->get('X-Inertia-Error-Bag');
        $errorBag = is_string($header) && '' !== $header ? $header : null;

        if ($this->flash instanceof FlashBag && !$this->expectsJson($request)) {
            $this->flash->setErrors($this->serializer->formErrors($exception->errors()), $errorBag);
            $this->flash->add('error', $exception->getMessage());

            return new RedirectResponse($request->headers->get('referer') ?: '/', Response::HTTP_SEE_OTHER);
        }

        $errors = $this->serializer->serialize($exception->errors());

        return new JsonResponse(
            ErrorEnvelope::body(ErrorEnvelope::VALIDATION_FAILED, $exception->getMessage())
            + ['errors' => null !== $errorBag ? [$errorBag => $errors] : $errors],
            $status,
        );
    }
}
