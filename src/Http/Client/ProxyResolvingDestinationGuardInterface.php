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
 * destination is refused) but does not pin the connection: the proxy resolves
 * the destination. The transport then reports the proxy's address as the
 * connected one, and exactly the addresses returned here are accepted for it.
 * A guard that does not implement this interface only has a proxy given as an
 * IP literal accepted; a proxy given by name is then checked by
 * {@see DestinationGuardInterface::assertConnected()} like any address.
 *
 * @api
 */
interface ProxyResolvingDestinationGuardInterface extends DestinationGuardInterface
{
    /**
     * The addresses of the proxy host, a name or an IP literal: the client
     * calls it for both, a literal before any connection. The proxy itself may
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
