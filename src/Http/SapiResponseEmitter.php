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

use Middag\Framework\Http\Contract\ResponseEmitterInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Default emitter: `Response::send()`.
 *
 * `send()` writes the status line and the headers, then the body through
 * `sendContent()`, so a `StreamedResponse` or a `BinaryFileResponse` streams
 * chunk by chunk and is never held in memory as one string.
 *
 * @api
 */
final readonly class SapiResponseEmitter implements ResponseEmitterInterface
{
    public function emit(Response $response): void
    {
        $response->send();
    }
}
