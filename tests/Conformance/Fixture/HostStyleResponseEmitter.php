<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Fixture;

use Middag\Framework\Http\Contract\ResponseEmitterInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * A reference host emitter: the first value of a header replaces what the host
 * already sent, later values append, cookies always append, the body goes out
 * through `sendContent()` and nothing ends the request.
 *
 * @internal
 */
final class HostStyleResponseEmitter implements ResponseEmitterInterface
{
    public function emit(Response $response): void
    {
        if (!headers_sent()) {
            http_response_code($response->getStatusCode());

            foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
                foreach (array_values($values) as $index => $value) {
                    header($name . ': ' . $value, 0 === $index);
                }
            }

            foreach ($response->headers->getCookies() as $cookie) {
                header('Set-Cookie: ' . $cookie, false);
            }
        }

        $response->sendContent();
    }
}
