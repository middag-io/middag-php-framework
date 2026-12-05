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

/**
 * The request carries no CSRF token, or one that does not validate, or comes
 * from another origin.
 *
 * It is a 403 with the envelope code `csrf_token_mismatch`, never a non-standard
 * "page expired" status. The access gate raises it through the route access listener,
 * so the response goes through the exception renderer on every target.
 *
 * @api
 */
#[WithLogLevel(LogLevel::WARNING)]
final class MiddagCsrfTokenMismatchException extends MiddagAuthorizationException
{
    /** The `error` code of the envelope, a row of the one code table. */
    public const string ERROR_CODE = ErrorCode::CSRF_TOKEN_MISMATCH;

    public function getErrorCode(): string
    {
        return self::ERROR_CODE;
    }
}
