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

use Middag\Framework\Http\Controller\ApiResponses;
use Middag\Framework\Http\HttpKernel;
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
    /**
     * The requests dispatched by a kernel running with debug on. Weak keys:
     * an entry goes away with its request, and the request attributes stay
     * exactly those Symfony's RouterListener sets.
     *
     * @var null|WeakMap<Request, true>
     */
    private static ?WeakMap $debugRequests = null;

    /**
     * The `error` code of a mapped status: `not_found` for 404,
     * `method_not_allowed` for 405, `http_error` for any other status.
     */
    public static function errorCode(int $status): string
    {
        return match ($status) {
            Response::HTTP_NOT_FOUND => 'not_found',
            Response::HTTP_METHOD_NOT_ALLOWED => 'method_not_allowed',
            default => 'http_error',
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
     * by {@see HttpKernel} before the controller runs.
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
