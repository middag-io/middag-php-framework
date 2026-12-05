<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Exception;

use Psr\Log\LogLevel;
use Symfony\Component\HttpKernel\Attribute\WithLogLevel;
use Throwable;

/**
 * Authentication failure — user is not identified.
 *
 * Thrown when a request reaches a protected endpoint without valid
 * credentials (missing/expired token, no active session, anonymous/guest principal).
 *
 * Distinct from MiddagAuthorizationException (403): here the user is
 * unknown, not merely unauthorized.
 *
 * Maps to HTTP 401 in API responses. RFC 9110 requires a challenge on every
 * 401, so the constructor takes the `WWW-Authenticate` value and
 * {@see self::getHeaders()} returns it; the kernel's error listener copies it
 * onto the response. The default scheme is `Session`; a composition that
 * authenticates by token passes its own (`Bearer realm="api"`).
 *
 * @api
 */
#[WithLogLevel(LogLevel::NOTICE)]
class MiddagAuthenticationException extends MiddagException
{
    public function __construct(
        string $message = 'Authentication required.',
        private readonly string $challenge = 'Session',
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return '' === $this->challenge ? [] : ['WWW-Authenticate' => $this->challenge];
    }

    public function getStatusCode(): int
    {
        return 401;
    }
}
