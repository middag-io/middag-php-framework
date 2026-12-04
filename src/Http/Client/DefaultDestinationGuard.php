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

use Closure;
use Symfony\Component\HttpClient\Exception\TransportException;

/**
 * The standalone destination guard: public unicast addresses only.
 *
 * It refuses loopback, private (RFC 1918, ULA), link-local (cloud metadata
 * included), carrier-grade NAT, multicast, reserved and documentation ranges,
 * in IPv4 and IPv6, and every IPv6 form that embeds an IPv4 address
 * (IPv4-mapped, NAT64, 6to4, Teredo). A host name that resolves to several
 * addresses is refused when any of them is not public. A numeric host that is
 * not a canonical dotted quad (decimal, octal, hex or short forms such as
 * `2130706433`, `0177.0.0.1`, `127.1`) is refused: curl and the guard could
 * read it differently.
 *
 * DNS goes through an injectable seam, so a host and the conformance kit can
 * script the answers.
 *
 * @api
 */
final readonly class DefaultDestinationGuard implements ProxyResolvingDestinationGuardInterface
{
    /** @var list<string> */
    private const array BLOCKED = [
        // IPv4
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
        '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        // IPv6: unspecified, loopback, v4-mapped, v4-compatible (all in ::/8)
        '::/8', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32',
        '2002::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];

    /** @var Closure(string): (array<mixed>|string) */
    private Closure $resolver;

    /**
     * @param null|Closure(string): (array<mixed>|string) $resolver DNS seam: the addresses of a host name
     */
    public function __construct(?Closure $resolver = null)
    {
        $this->resolver = $resolver ?? $this->systemResolver(...);
    }

    public function pin(string $host, string $url): string
    {
        $host = rtrim(trim($host, "[] \t\n\r\0\x0B"), '.');

        if ('' === $host) {
            throw new TransportException(\sprintf('Empty host is blocked for "%s".', $url));
        }

        if (false !== filter_var($host, \FILTER_VALIDATE_IP)) {
            $this->assertPublic($host, $host, $url);

            return $host;
        }

        if (1 === preg_match('/^(?:0x[0-9a-f]*|\d+)(?:\.(?:0x[0-9a-f]*|\d+)){0,3}$/i', $host)) {
            throw new TransportException(\sprintf('Ambiguous numeric host "%s" is blocked for "%s".', $host, $url));
        }

        if (str_contains($host, '%')) {
            throw new TransportException(\sprintf('Host "%s" is blocked for "%s".', $host, $url));
        }

        $answer = ($this->resolver)($host);
        $addresses = array_values(array_filter((array) $answer, static fn ($ip): bool => \is_string($ip) && false !== filter_var($ip, \FILTER_VALIDATE_IP)));

        if ([] === $addresses) {
            throw new TransportException(\sprintf('Could not resolve host "%s" for "%s".', $host, $url));
        }

        // One private address in the answer is enough to refuse the host.
        foreach ($addresses as $ip) {
            $this->assertPublic($ip, $host, $url);
        }

        return $addresses[0];
    }

    public function resolveProxy(string $host): array
    {
        $host = rtrim(trim($host, "[] \t\n\r\0\x0B"), '.');

        if ('' === $host) {
            throw new TransportException('Empty proxy host.');
        }

        if (false !== filter_var($host, \FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $addresses = array_values(array_filter((array) ($this->resolver)($host), static fn ($ip): bool => \is_string($ip) && false !== filter_var($ip, \FILTER_VALIDATE_IP)));

        if ([] === $addresses) {
            throw new TransportException(\sprintf('Could not resolve proxy host "%s".', $host));
        }

        return $addresses;
    }

    public function assertConnected(string $ip, string $url): void
    {
        $ip = trim($ip, '[]');

        if (false === filter_var($ip, \FILTER_VALIDATE_IP)) {
            throw new TransportException(\sprintf('Connected address "%s" is not an IP, blocked for "%s".', $ip, $url));
        }

        $this->assertPublic($ip, null, $url);
    }

    /**
     * Whether the address is outside every blocked range.
     */
    public static function isPublic(string $ip): bool
    {
        $packed = @inet_pton($ip);

        if (false === $packed) {
            return false;
        }

        foreach (self::BLOCKED as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $netPacked = inet_pton($net);

            if (\strlen($netPacked) === \strlen($packed) && self::matches($packed, $netPacked, (int) $bits)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function systemResolver(string $host): array
    {
        $addresses = [];

        foreach (gethostbynamel($host) ?: [] as $ip) {
            $addresses[] = $ip;
        }

        foreach (@dns_get_record($host, \DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        return $addresses;
    }

    private static function matches(string $packed, string $net, int $bits): bool
    {
        $bytes = intdiv($bits, 8);

        if (substr($packed, 0, $bytes) !== substr($net, 0, $bytes)) {
            return false;
        }

        $rest = $bits % 8;

        if (0 === $rest) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (\ord($packed[$bytes]) & $mask) === (\ord($net[$bytes]) & $mask);
    }

    private function assertPublic(string $ip, ?string $host, string $url): void
    {
        if (self::isPublic($ip)) {
            return;
        }

        throw new TransportException(null !== $host
            ? \sprintf('Host "%s" is blocked for "%s".', $host, $url)
            : \sprintf('IP "%s" is blocked for "%s".', $ip, $url));
    }
}
