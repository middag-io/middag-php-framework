<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging;

use Middag\Framework\Logging\Contract\OriginResolverInterface;
use Symfony\Component\HttpFoundation\Exception\ConflictingHeadersException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Null origin resolver — reports `cli` when running under CLI SAPI, `ip:<address>`
 * of who made the request when REMOTE_ADDR is available, otherwise `system`.
 *
 * Behind a proxy that the application trusts ({@see Request::setTrustedProxies()}),
 * it is the address that the proxy says, and not the one of the proxy. With no
 * trusted proxy, or with headers that disagree, it is REMOTE_ADDR: anybody can
 * write the header.
 *
 * @api
 */
final class NullOriginResolver implements OriginResolverInterface
{
    public function resolve(): string
    {
        // PHPUnit always runs under the cli SAPI (R-05).
        return PHP_SAPI === 'cli' ? 'cli' : self::ofServer($_SERVER);
    }

    /**
     * @param array<array-key, mixed> $server
     *
     * @return non-empty-string
     *
     * @internal
     */
    public static function ofServer(array $server): string
    {
        $remote = $server['REMOTE_ADDR'] ?? null;

        if (!is_string($remote) || $remote === '') {
            return 'system';
        }

        if (Request::getTrustedProxies() === []) {
            return 'ip:' . $remote;
        }

        try {
            return 'ip:' . ((new Request(server: $server))->getClientIp() ?? $remote);
        } catch (ConflictingHeadersException) {
            return 'ip:' . $remote;
        }
    }
}
