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

use Middag\Framework\Http\Request\ExpectsJson;
use Middag\Framework\Http\Response\ErrorEnvelope;
use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\ErrorLogFallbackLogger;
use Middag\Framework\Logging\FailSafeLogger;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\Request as SfRequest;
use Symfony\Component\HttpFoundation\Response as SfResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface as SfHttpKernelInterface;
use Throwable;

/**
 * Standalone kernel: a Symfony `HttpKernelInterface` over a PSR-15 pipeline.
 *
 * It exists for the standalone composition that still keeps its session, flash
 * and CSRF steps in PSR-15 middleware in front of the framework's kernel. The
 * pipeline ends in a {@see Psr15RequestHandler} over Symfony's `HttpKernel`:
 *
 * ```php
 * $kernel = $container->get(HttpKernelInterface::class); // Symfony's HttpKernel
 * $pipeline = new MiddlewareDispatcher(
 *     new Psr15RequestHandler($kernel),
 *     new StartSessionMiddleware(...),
 *     new ShareFlashMiddleware(...),
 *     new VerifyCsrfMiddleware(...),
 * );
 * (new StandaloneKernel($pipeline))->handle($request)->send(); // $request: built by the entry point
 * ```
 *
 * The failures of the request itself are the inner kernel's business: its
 * `ErrorListener` logs them once and its renderer answers. This class answers
 * only a throwable that escapes the pipeline (one thrown by a PSR-15
 * middleware in front of the kernel), and logs a 5xx of those, because no
 * `ErrorListener` saw it.
 *
 * It leaves with the PSR-15 pipeline: the standalone composition moves
 * sessions and CSRF to kernel listeners and enters at Symfony's `HttpKernel`.
 *
 * @api
 */
final readonly class StandaloneKernel implements SfHttpKernelInterface
{
    private Psr17Factory $psr17;

    private HttpFoundationFactory $toFoundation;

    private PsrHttpFactory $toPsr;

    private LoggerInterface $errorLogger;

    /**
     * @param null|LoggerInterface $logger the host's PSR-3 logger (the PHP error log when null); this class wraps it as the kernel wraps the logger of its `ErrorListener`, in `FailSafeLogger(RedactingLogger(...))`
     */
    public function __construct(
        private RequestHandlerInterface $inner,
        private bool $debug = false,
        ?LoggerInterface $logger = null,
        ?SecretRedactorInterface $redactor = null,
    ) {
        $this->errorLogger = new FailSafeLogger(new RedactingLogger($logger ?? new ErrorLogFallbackLogger(), $redactor ?? new DefaultSecretRedactor()));
        $this->psr17 = new Psr17Factory();
        $this->toFoundation = new HttpFoundationFactory();
        $this->toPsr = new PsrHttpFactory($this->psr17, $this->psr17, $this->psr17, $this->psr17);
    }

    /**
     * Handle a Symfony HttpFoundation Request and return an HttpFoundation Response.
     *
     * Converts: SfRequest to PSR-7 ServerRequest, through the pipeline, PSR-7
     * Response to SfResponse. The returned response is prepared for the request
     * ({@see SfResponse::prepare()}, UTF-8 charset by default), as Symfony's
     * ResponseListener does, an error response included: a HEAD request gets
     * no body.
     *
     * A throwable that escapes the pipeline is answered as the kernel answers a
     * failure: a typed MiddagException or a Symfony HTTP exception keeps its
     * status (and headers), a request exception is a 400, anything else a 500,
     * rendered by {@see DefaultExceptionRenderer} with this kernel's debug flag
     * (JSON for a client that asks for it). A 5xx is logged through the
     * redacting, fail-safe error logger: the host's logger, or the PHP error log
     * ({@see ErrorLogFallbackLogger}) when none was given, behind
     * {@see RedactingLogger} and {@see FailSafeLogger}.
     *
     * With `$catch` false nothing is caught, as in Symfony's HttpKernel: the
     * throwable propagates (a request exception as a BadRequestHttpException).
     * `$type` has no effect: a sub-request runs exactly as a main request.
     */
    public function handle(SfRequest $request, int $type = self::MAIN_REQUEST, bool $catch = true): SfResponse
    {
        return $this->prepare($this->respond($request, $catch), $request);
    }

    private function prepare(SfResponse $response, SfRequest $request): SfResponse
    {
        if (null === $response->getCharset()) {
            $response->setCharset('UTF-8');
        }

        return $response->prepare($request);
    }

    private function respond(SfRequest $request, bool $catch): SfResponse
    {
        try {
            $psrResponse = $this->inner->handle($this->toPsr->createRequest($request));

            return $this->toFoundation->createResponse($psrResponse);
        } catch (Throwable $throwable) {
            if ($throwable instanceof RequestExceptionInterface) {
                $throwable = new BadRequestHttpException($throwable->getMessage(), $throwable);
            }

            if (!$catch) {
                throw $throwable;
            }

            return $this->answer($throwable, $request);
        }
    }

    private function answer(Throwable $throwable, SfRequest $request): SfResponse
    {
        $status = $throwable instanceof HttpExceptionInterface ? $throwable->getStatusCode() : SfResponse::HTTP_INTERNAL_SERVER_ERROR;

        if ($status < SfResponse::HTTP_BAD_REQUEST) {
            $status = SfResponse::HTTP_INTERNAL_SERVER_ERROR;
        }

        if ($status >= SfResponse::HTTP_INTERNAL_SERVER_ERROR) {
            // The exception message is in the log message, not in a
            // placeholder, so the redaction of the message reaches it.
            $this->errorLogger->error(sprintf('Unhandled exception rendered as %d: %s', $status, $throwable->getMessage()), [
                'exception' => $throwable,
            ]);
        }

        // A 4xx shows its message only for an exception thrown on purpose (a
        // typed one, or an HTTP exception with no previous): any other message
        // may echo client input.
        $message = $status < SfResponse::HTTP_INTERNAL_SERVER_ERROR && '' !== $throwable->getMessage() && !$throwable->getPrevious() instanceof Throwable
            ? $throwable->getMessage()
            : (SfResponse::$statusTexts[$status] ?? 'Error');

        $response = (new DefaultExceptionRenderer($this->debug))->render(
            $throwable,
            $request,
            $status,
            ErrorEnvelope::errorCode($status),
            SfResponse::HTTP_INTERNAL_SERVER_ERROR === $status ? 'Server Error' : $message,
            ExpectsJson::check($request),
        );

        if ($throwable instanceof HttpExceptionInterface) {
            $response->headers->add($throwable->getHeaders());
        }

        return $response;
    }
}
