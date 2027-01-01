<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Exception;

/**
 * The one table of error codes. The exception renderer, the validation
 * response, the access gate and the fatal-error handler all read it, and no
 * other place lists a code.
 *
 * | Condition | code |
 * |---|---|
 * | status 500 or more | `server_error`, always; a declared code is ignored |
 * | 404 | `not_found` |
 * | 405 | `method_not_allowed` |
 * | 401 | `unauthorized` |
 * | 403 | `forbidden` |
 * | 409 | `conflict` |
 * | 422 | `validation_failed` |
 * | 429 | `rate_limited` |
 * | any other status | `http_error` |
 *
 * A 4xx exception may declare its own code through `getErrorCode()`
 * (`csrf_token_mismatch` for {@see MiddagCsrfTokenMismatchException}); it is
 * honoured only when it matches {@see self::DECLARED_PATTERN}.
 *
 * @api
 */
final class ErrorCode
{
    public const string SERVER_ERROR = 'server_error';

    public const string UNAUTHORIZED = 'unauthorized';

    public const string FORBIDDEN = 'forbidden';

    public const string NOT_FOUND = 'not_found';

    public const string METHOD_NOT_ALLOWED = 'method_not_allowed';

    public const string CONFLICT = 'conflict';

    public const string VALIDATION_FAILED = 'validation_failed';

    public const string RATE_LIMITED = 'rate_limited';

    public const string HTTP_ERROR = 'http_error';

    /** Declared by {@see MiddagCsrfTokenMismatchException}; no status maps to it. */
    public const string CSRF_TOKEN_MISMATCH = 'csrf_token_mismatch';

    /** The shape a declared code must have to be honoured. */
    public const string DECLARED_PATTERN = '/^[a-z][a-z0-9_]*$/D';

    /** The problem+json `type` is this prefix plus the resolved code. */
    public const string PROBLEM_TYPE_PREFIX = 'urn:middag:error:';

    private function __construct() {}

    /**
     * The code of a failure with `$status`, `$declared` being the code its
     * exception declares (`getErrorCode()`), if any. A 5xx is always
     * `server_error`; on a 4xx a well-formed declared code wins over the
     * status row.
     */
    public static function resolve(int $status, ?string $declared = null): string
    {
        if ($status >= 500) {
            return self::SERVER_ERROR;
        }

        if ($status >= 400 && $declared !== null && 1 === preg_match(self::DECLARED_PATTERN, $declared)) {
            return $declared;
        }

        return match ($status) {
            401 => self::UNAUTHORIZED,
            403 => self::FORBIDDEN,
            404 => self::NOT_FOUND,
            405 => self::METHOD_NOT_ALLOWED,
            409 => self::CONFLICT,
            422 => self::VALIDATION_FAILED,
            429 => self::RATE_LIMITED,
            default => self::HTTP_ERROR,
        };
    }

    /**
     * The problem+json `type` of a resolved code: `urn:middag:error:<code>`,
     * so it differs per class exactly when the class declares a code.
     */
    public static function problemType(string $code): string
    {
        return self::PROBLEM_TYPE_PREFIX . $code;
    }
}
