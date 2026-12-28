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
use InvalidArgumentException;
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
 * One host of an internal network may be named (`$internalHost`): it is reached at
 * the address it has, and every other host is checked as before. It names one
 * host, and never a network.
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

    /**
     * The ranges a proxy address may not be in: link-local (cloud metadata
     * included), the AWS IPv6 metadata address, unspecified, multicast and
     * broadcast. A private or loopback proxy is allowed.
     *
     * @var list<string>
     */
    private const array PROXY_BLOCKED = [
        '0.0.0.0/8', '169.254.0.0/16', '224.0.0.0/4', '255.255.255.255/32',
        '::/128', 'fe80::/10', 'fd00:ec2::254/128', 'ff00::/8',
    ];

    /** @var Closure(string): (array<mixed>|string) */
    private Closure $resolver;

    private ?string $internalHost;

    /**
     * @param null|Closure(string): (array<mixed>|string) $resolver     DNS seam: the addresses of a host name
     * @param null|string                                 $internalHost the one host accepted at a private address: a name or an IP address, with no scheme and no port
     *
     * @throws InvalidArgumentException when `$internalHost` is not one host
     */
    public function __construct(?Closure $resolver = null, ?string $internalHost = null)
    {
        $this->resolver = $resolver ?? $this->systemResolver(...);
        $this->internalHost = null === $internalHost ? null : self::normalized($internalHost);

        if (null !== $this->internalHost && false === filter_var($this->internalHost, \FILTER_VALIDATE_IP) && 1 !== preg_match('/^[a-z0-9_]([a-z0-9._-]*[a-z0-9_])?$/', $this->internalHost)) {
            throw new InvalidArgumentException(\sprintf('"%s" is not one host: name it as in "erp.internal" or "10.0.0.5", with no scheme, no port and no wildcard.', $internalHost));
        }
    }

    public function pin(string $host, string $url): string
    {
        $host = rtrim(trim($host, "[] \t\n\r\0\x0B"), '.');

        if ('' === $host) {
            throw new TransportException(\sprintf('Empty host is blocked for "%s".', $url));
        }

        $named = $this->isInternalHost($host);

        if (false !== filter_var($host, \FILTER_VALIDATE_IP)) {
            if (!$named) {
                $this->assertPublic($host, $host, $url);
            }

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

        // One private address in the answer is enough to refuse a host that was not named.
        foreach ($named ? [] : $addresses as $ip) {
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

        $addresses = false !== filter_var($host, \FILTER_VALIDATE_IP)
            ? [$host]
            : array_values(array_filter((array) ($this->resolver)($host), static fn ($ip): bool => \is_string($ip) && false !== filter_var($ip, \FILTER_VALIDATE_IP)));

        if ([] === $addresses) {
            throw new TransportException(\sprintf('Could not resolve proxy host "%s".', $host));
        }

        foreach ($addresses as $ip) {
            if (!$this->isAllowedProxyAddress($ip)) {
                throw new TransportException(\sprintf('The proxy host "%s" is at a link-local, metadata, multicast or unspecified address and is refused.', $host));
            }
        }

        return $addresses;
    }

    public function assertConnected(string $ip, string $url): void
    {
        $ip = trim($ip, '[]');

        if (false === filter_var($ip, \FILTER_VALIDATE_IP)) {
            throw new TransportException(\sprintf('Connected address "%s" is not an IP, blocked for "%s".', $ip, $url));
        }

        if (!$this->isInternalHost((string) parse_url($url, \PHP_URL_HOST))) {
            $this->assertPublic($ip, null, $url);
        }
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
            // Every BLOCKED entry is a literal, valid CIDR, so inet_pton()
            // cannot fail here; the cast states that, and an empty string
            // could never match the packed length anyway.
            $netPacked = (string) inet_pton($net);

            if (\strlen($netPacked) === \strlen($packed) && self::matches($packed, $netPacked, (int) $bits)) {
                return false;
            }
        }

        return true;
    }

    private function isInternalHost(string $host): bool
    {
        return null !== $this->internalHost && self::normalized($host) === $this->internalHost;
    }

    private static function normalized(string $host): string
    {
        return strtolower(rtrim(trim($host, '[]'), '.'));
    }

    /**
     * Whether a proxy may sit at the address: outside {@see self::PROXY_BLOCKED},
     * with an IPv4 address embedded in an IPv6 one (IPv4-mapped, NAT64)
     * checked as that IPv4 address.
     */
    private function isAllowedProxyAddress(string $ip): bool
    {
        $packed = @inet_pton($ip);

        if (false === $packed) {
            return false;
        }

        if (16 === \strlen($packed) && (self::matches($packed, (string) inet_pton('::ffff:0:0'), 96) || self::matches($packed, (string) inet_pton('64:ff9b::'), 96))) {
            $packed = substr($packed, 12);
        }

        foreach (self::PROXY_BLOCKED as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $netPacked = (string) inet_pton($net);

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
