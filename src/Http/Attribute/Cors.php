<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Attribute;

use Attribute;
use InvalidArgumentException;

/**
 * Declares per-route CORS for a controller action (method- or class-level). The
 * one of the method wins; then, class by class from the concrete one up, the one
 * of the method that it replaced and the one of the class, with their traits.
 *
 * The kernel answers a CORS preflight (an OPTIONS request with `Origin` and
 * `Access-Control-Request-Method`) only for a route that carries this
 * attribute: it matches the route by path with the requested method, before
 * authentication, and answers 204 with `Access-Control-Allow-Origin`,
 * `Access-Control-Allow-Methods` (`$methods`, or the requested method when the
 * list is empty), `Access-Control-Allow-Headers` (`$headers`),
 * `Access-Control-Allow-Credentials` and `Access-Control-Max-Age` (`$maxAge`).
 * A requested method outside `$methods` gets no CORS header. Without the
 * attribute there is no preflight answer: the OPTIONS request is matched like
 * any other method (usually a 405 with `Allow`).
 *
 * The actual response (success or error, the kernel's 401, 422 and 500
 * included) gets `Access-Control-Allow-Origin`,
 * `Access-Control-Allow-Credentials` and `Access-Control-Expose-Headers`.
 *
 * A non-wildcard origin list echoes the request `Origin` only when it is on the
 * list, never another origin, and adds `Vary: Origin`; any other origin gets no
 * CORS header, and so does every origin when the list is empty. The wildcard is
 * written on purpose and cannot be combined with credentials.
 *
 * Symfony has no CORS attribute (its ecosystem uses NelmioCorsBundle's YAML
 * config), so this is framework-owned and platform-agnostic.
 *
 * @api
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_CLASS)]
final readonly class Cors
{
    /**
     * @param list<string> $origins       which sites may read the answer, such as `['https://app.example.com']`, or `['*']` for any; none when it says nothing
     * @param list<string> $methods       `Access-Control-Allow-Methods`
     * @param list<string> $headers       `Access-Control-Allow-Headers`
     * @param list<string> $exposeHeaders `Access-Control-Expose-Headers`
     */
    public function __construct(
        public array $origins = [],
        public array $methods = [],
        public array $headers = [],
        public bool $credentials = false,
        public array $exposeHeaders = [],
        public ?int $maxAge = null,
    ) {
        if ($credentials && in_array('*', $origins, true)) {
            throw new InvalidArgumentException('CORS: credentials cannot be combined with the wildcard origin "*".');
        }
    }
}
