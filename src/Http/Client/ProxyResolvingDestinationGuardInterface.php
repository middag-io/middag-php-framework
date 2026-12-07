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
 * A {@see DestinationGuardInterface} that can also name the addresses of a
 * proxy host through its own DNS seam (FW-023).
 *
 * With a proxy active, {@see GuardedHttpClient} still calls
 * {@see DestinationGuardInterface::pin()} for the destination (a private
 * destination is refused). It calls {@see self::resolveProxy()} once per
 * request, on the first hop that uses the proxy and before any request is
 * handed to the transport, for a proxy given by name as for an IP literal,
 * and reuses the answer on later hops. For a name, the first IP address
 * returned is the one the transport connects to (the name is replaced by it,
 * except for an `https://` proxy, whose certificate is verified against the
 * name), and only that address is accepted as the proxy's when the
 * connection is made; an answer without an IP address is refused before any
 * request. A guard that does not implement this interface has only a proxy
 * given as an IP literal accepted: a proxy given by name is refused before
 * any request.
 *
 * @api
 */
interface ProxyResolvingDestinationGuardInterface extends DestinationGuardInterface
{
    /**
     * The addresses of the proxy host, a name or an IP literal: the client
     * calls it for both, before any connection, with the proxy host as it was
     * configured (never with an address it pinned). For a name, the first IP
     * address of the list is the one connected to. The proxy itself may
     * be private, so no public-address check is made here; a guard refuses the
     * addresses no proxy can sit at (the default refuses link-local, cloud
     * metadata, multicast and unspecified addresses).
     *
     * @param string $host the proxy host, without IPv6 brackets
     *
     * @return list<string>
     *
     * @throws TransportExceptionInterface when the host does not resolve or its address is refused
     */
    public function resolveProxy(string $host): array;
}
