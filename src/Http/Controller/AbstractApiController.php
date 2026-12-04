<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Abstract base API controller — forces JSON responses and standardizes the response envelope.
 *
 * {@see isJson()} is hardwired to true, so every response is JSON regardless of the request
 * Accept header. {@see self::jsonResponse()} wraps the payload in a `success` envelope: it derives
 * `success` from the 2xx status (preserving a caller-supplied `success`) and boxes non-array
 * data under a `data` key. The error and status helpers (`errorResponse()`, `created()`,
 * `noContent()`, `notFound()`, `forbidden()`, `unauthorized()`) come from {@see ApiResponses},
 * which a host API base that cannot extend this class uses directly. Public for subclassing:
 * subclasses and platform adapters add platform-specific auth (token, sesskey, etc.).
 *
 * @api
 */
abstract class AbstractApiController extends AbstractController
{
    use ApiResponses;

    /**
     * Always true for API controllers — every response is JSON.
     */
    protected function isJson(): bool
    {
        return true;
    }

    /**
     * Return a JSON response wrapped in the standard success envelope.
     *
     * Non-array `$data` is boxed under a `data` key. A `success` flag is derived
     * from the 2xx range of `$status` unless the payload already supplies one.
     */
    protected function jsonResponse(mixed $data, int $status = Response::HTTP_OK): JsonResponse
    {
        $payload = is_array($data) ? $data : ['data' => $data];

        $payload['success'] ??= $status >= Response::HTTP_OK && $status < Response::HTTP_MULTIPLE_CHOICES;

        return parent::jsonResponse($payload, $status);
    }
}
