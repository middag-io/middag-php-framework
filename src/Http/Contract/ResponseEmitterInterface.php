<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Contract;

use Middag\Framework\Http\SapiResponseEmitter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends a finished HttpFoundation response to the client.
 *
 * The entry code of a host is: build the request, handle it, emit the
 * response, then terminate the kernel. The framework default
 * ({@see SapiResponseEmitter}) calls `send()`. A host
 * that has already sent headers, or that owns the end of the request, ships its
 * own emitter. A host emitter writes the body with `sendContent()` (never by
 * casting it to a string, so `StreamedResponse` and `BinaryFileResponse`
 * stream) and does not call `fastcgi_finish_request()` or `flush()` itself.
 *
 * @api
 */
interface ResponseEmitterInterface
{
    public function emit(Response $response): void;
}
