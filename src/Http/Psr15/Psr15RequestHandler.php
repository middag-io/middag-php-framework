<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Psr15;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Bridge\PsrHttpMessage\HttpFoundationFactoryInterface;
use Symfony\Bridge\PsrHttpMessage\HttpMessageFactoryInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The optional PSR-15 edge of the kernel.
 *
 * Converts the PSR-7 request to HttpFoundation, calls
 * {@see HttpKernelInterface::handle()} as a main request with `catch: true`,
 * and converts the response back to PSR-7. It exists for one case: a component
 * that composes PSR-15 middleware around the kernel. No host entry point goes
 * through it.
 *
 * A PSR-7 response cannot stream: a `StreamedResponse` or a
 * `BinaryFileResponse` reaches this edge buffered. Code that streams enters at
 * HttpFoundation instead.
 *
 * It does not call `terminate()`: the code that emits the response owns it.
 *
 * @api
 */
final readonly class Psr15RequestHandler implements RequestHandlerInterface
{
    private HttpFoundationFactoryInterface $foundationFactory;

    private HttpMessageFactoryInterface $messageFactory;

    public function __construct(
        private HttpKernelInterface $kernel,
        ?HttpFoundationFactoryInterface $foundationFactory = null,
        ?HttpMessageFactoryInterface $messageFactory = null,
    ) {
        $psr17 = new Psr17Factory();

        $this->foundationFactory = $foundationFactory ?? new HttpFoundationFactory();
        $this->messageFactory = $messageFactory ?? new PsrHttpFactory($psr17, $psr17, $psr17, $psr17);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $response = $this->kernel->handle(
            $this->foundationFactory->createRequest($request),
            HttpKernelInterface::MAIN_REQUEST,
            true,
        );

        return $this->messageFactory->createResponse($response);
    }
}
