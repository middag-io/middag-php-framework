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
use RuntimeException;
use Symfony\Component\HttpKernel\Attribute\WithLogLevel;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Root exception for the MIDDAG framework.
 *
 * All framework exceptions extend this class, enabling typed catch
 * for any MIDDAG error: `catch (MiddagException $e)`.
 *
 * Subclasses override `getStatusCode()` to provide the appropriate
 * HTTP status code. The root implements Symfony's {@see HttpExceptionInterface}
 * (without extending `HttpException`), so the kernel's error listener reads the
 * status and the failure headers of every framework exception, and honours
 * `#[WithLogLevel]` and the exceptions mapping for it, while the status stays a
 * property of the class and not of the instance.
 *
 * @api
 */
#[WithLogLevel(LogLevel::ERROR)]
abstract class MiddagException extends RuntimeException implements HttpExceptionInterface
{
    /**
     * HTTP status code for API/controller error handling.
     */
    public function getStatusCode(): int
    {
        return 500;
    }

    /**
     * Response headers that belong to the failure (`Allow` on a 405,
     * `WWW-Authenticate` on a 401, `Retry-After`, ...). None by default.
     *
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return [];
    }

    /**
     * The `error` code a class declares for its 4xx envelope and problem
     * `type`, or null when the code comes from the status table. A code is
     * honoured only on a 4xx and only when it matches `^[a-z][a-z0-9_]*$`.
     */
    public function getErrorCode(): ?string
    {
        return null;
    }
}
