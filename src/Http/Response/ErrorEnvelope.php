<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Response;

use Middag\Framework\Exception\MiddagCsrfTokenMismatchException;
use Middag\Framework\Http\Controller\ApiResponses;
use Middag\Framework\Http\EventListener\DebugMarkListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use WeakMap;

/**
 * The one JSON error envelope, `{success: false, error, message}`, shared by
 * the exception renderer, the validation response and the API controller
 * helpers, with the machine code each HTTP status maps to.
 *
 * @internal
 */
final class ErrorEnvelope
{
    /** Any 5xx, a `MiddagException` included. */
    public const string SERVER_ERROR = 'server_error';

    /** 401. */
    public const string UNAUTHORIZED = 'unauthorized';

    /** 403. */
    public const string FORBIDDEN = 'forbidden';

    /** 404. */
    public const string NOT_FOUND = 'not_found';

    /** 405. */
    public const string METHOD_NOT_ALLOWED = 'method_not_allowed';

    /** 422, a failed validation. */
    public const string VALIDATION_FAILED = 'validation_failed';

    /** Any other 4xx. */
    public const string HTTP_ERROR = 'http_error';

    /**
     * The 403 of a request whose CSRF token is missing or does not match. No
     * status maps to it: {@see MiddagCsrfTokenMismatchException} declares it
     * through `getErrorCode()`, which the renderer honours on a 4xx.
     */
    public const string CSRF_TOKEN_MISMATCH = MiddagCsrfTokenMismatchException::ERROR_CODE;

    /**
     * The requests dispatched by a kernel running with debug on. Weak keys:
     * an entry goes away with its request, and the request attributes stay
     * exactly those Symfony's RouterListener sets.
     *
     * @var null|WeakMap<Request, true>
     */
    private static ?WeakMap $debugRequests = null;

    /**
     * The `error` code of a status, from the one table of the envelope:
     * `server_error` for any 5xx, `unauthorized` (401), `forbidden` (403),
     * `not_found` (404), `method_not_allowed` (405), `validation_failed`
     * (422) and `http_error` for any other status.
     */
    public static function errorCode(int $status): string
    {
        if ($status >= Response::HTTP_INTERNAL_SERVER_ERROR) {
            return self::SERVER_ERROR;
        }

        return match ($status) {
            Response::HTTP_UNAUTHORIZED => self::UNAUTHORIZED,
            Response::HTTP_FORBIDDEN => self::FORBIDDEN,
            Response::HTTP_NOT_FOUND => self::NOT_FOUND,
            Response::HTTP_METHOD_NOT_ALLOWED => self::METHOD_NOT_ALLOWED,
            Response::HTTP_UNPROCESSABLE_ENTITY => self::VALIDATION_FAILED,
            default => self::HTTP_ERROR,
        };
    }

    /**
     * The envelope body.
     *
     * @return array{success: false, error: string, message: string}
     */
    public static function body(string $errorCode, string $message): array
    {
        return [
            'success' => false,
            'error' => $errorCode,
            'message' => $message,
        ];
    }

    /**
     * Record the debug flag of the kernel that dispatches `$request`; called
     * by {@see DebugMarkListener} before the router runs.
     */
    public static function markDebug(Request $request, bool $debug): void
    {
        self::$debugRequests ??= new WeakMap();

        if ($debug) {
            self::$debugRequests[$request] = true;
        } else {
            unset(self::$debugRequests[$request]);
        }
    }

    /**
     * Whether the kernel that dispatched `$request` runs with debug on, for
     * {@see ApiResponses::errorResponse()}.
     */
    public static function debugEnabled(?Request $request): bool
    {
        return $request instanceof Request && isset(self::$debugRequests[$request]);
    }
}
