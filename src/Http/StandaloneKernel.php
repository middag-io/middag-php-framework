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

use Middag\Framework\Http\Contract\HttpKernelInterface;
use Middag\Framework\Http\Response\ThrowableResponseMapper;
use Middag\Framework\Logging\ErrorLogFallbackLogger;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Request as SfRequest;
use Symfony\Component\HttpFoundation\Response as SfResponse;
use Symfony\Component\HttpKernel\HttpKernelInterface as SfHttpKernelInterface;
use Throwable;

/**
 * Standalone kernel — Symfony HttpKernel adapter over any PSR-15 handler.
 *
 * Bridges the Symfony HttpKernel lifecycle (HttpKernelInterface) to a PSR-15
 * RequestHandler. Use for deployment without Moodle or WordPress: CLI workers,
 * microservices, API-only containers.
 *
 * `$inner` is any PSR-15 {@see RequestHandlerInterface} — the framework's
 * {@see HttpKernelInterface} satisfies it, and
 * so does a PSR-15 middleware dispatcher, letting callers compose
 * StartSession/ShareFlash/VerifyCsrf in front of the kernel without a shim.
 *
 * @api
 */
final readonly class StandaloneKernel implements SfHttpKernelInterface
{
    private Psr17Factory $psr17;

    private HttpFoundationFactory $toFoundation;

    private PsrHttpFactory $toPsr;

    public function __construct(
        private RequestHandlerInterface $inner,
        private bool $debug = false,
    ) {
        $this->psr17 = new Psr17Factory();
        $this->toFoundation = new HttpFoundationFactory();
        $this->toPsr = new PsrHttpFactory($this->psr17, $this->psr17, $this->psr17, $this->psr17);
    }

    /**
     * Handle a Symfony HttpFoundation Request and return an HttpFoundation Response.
     *
     * Converts: SfRequest → PSR-7 ServerRequest → PSR-7 Response → SfResponse.
     * The returned response is prepared for the request
     * ({@see SfResponse::prepare()}, UTF-8 charset by default), as Symfony's
     * ResponseListener does, an error response included: a HEAD request gets
     * no body.
     *
     * A throwable that escapes the inner handler (one thrown by a PSR-15
     * middleware in front of the kernel, say) is mapped as {@see HttpKernel}
     * maps it: a typed MiddagException or a Symfony HTTP exception keeps its
     * status (and headers), a request exception is a 400, anything else a 500,
     * rendered by {@see DefaultExceptionRenderer} with this kernel's debug flag
     * (JSON for a client that asks for it). A 5xx is logged to the PHP error
     * log through {@see ErrorLogFallbackLogger}.
     *
     * With `$catch` false nothing is caught, as in Symfony's HttpKernel: the
     * throwable propagates, from the inner {@see HttpKernel} too (a request
     * exception as a BadRequestHttpException, a routing failure as a
     * NotFoundHttpException or MethodNotAllowedHttpException). `$type` has no
     * effect: the inner handler is a PSR-15 pipeline with no kernel events, so
     * a sub-request runs exactly as a main request.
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
            $psrRequest = $this->toPsr->createRequest($request);

            if (!$catch) {
                $psrRequest = $psrRequest->withAttribute(ThrowableResponseMapper::NO_CATCH_ATTRIBUTE, true);
            }

            $psrResponse = $this->inner->handle($psrRequest);

            return $this->toFoundation->createResponse($psrResponse);
        } catch (Throwable $throwable) {
            if (!$catch) {
                throw ThrowableResponseMapper::escaping($throwable);
            }

            return ThrowableResponseMapper::map(
                ThrowableResponseMapper::unwrap($throwable),
                $request,
                ThrowableResponseMapper::isJsonRequest($request),
                new DefaultExceptionRenderer($this->debug, new ErrorLogFallbackLogger()),
            );
        }
    }
}
