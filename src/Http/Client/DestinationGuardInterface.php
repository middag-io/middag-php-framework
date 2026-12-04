<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Client;

use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * The host's decision about where an outgoing request may connect (FW-023).
 *
 * {@see GuardedHttpClient} calls {@see self::pin()} before the first request and
 * before every redirect hop, and {@see self::assertConnected()} when the
 * transport reports the address it connected to. A refusal is always a
 * {@see TransportExceptionInterface}, so callers catch one interface whatever
 * the host.
 *
 * @api
 */
interface DestinationGuardInterface
{
    /**
     * Checks the destination and returns the IP address the request must
     * connect to. The client pins that address through the `resolve` option, so
     * DNS is not resolved a second time.
     *
     * @param string $host the host of the URL, without IPv6 brackets
     * @param string $url  the full URL of this hop
     *
     * @throws TransportExceptionInterface when the destination is refused
     */
    public function pin(string $host, string $url): string;

    /**
     * Checks the address the transport actually connected to.
     *
     * @param string $ip  the `primary_ip` reported by the transport
     * @param string $url the URL of the response
     *
     * @throws TransportExceptionInterface when the address is refused
     */
    public function assertConnected(string $ip, string $url): void;
}
