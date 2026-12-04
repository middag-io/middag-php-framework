<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Client;

use Middag\Framework\Http\Client\DefaultDestinationGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * The ranges and the numeric forms of the standalone guard.
 *
 * @internal
 */
#[CoversClass(DefaultDestinationGuard::class)]
final class DefaultDestinationGuardTest extends TestCase
{
    #[Test]
    #[DataProvider('blocked')]
    public function aBlockedRangeIsNotPublic(string $ip): void
    {
        self::assertFalse(DefaultDestinationGuard::isPublic($ip));
    }

    #[Test]
    #[DataProvider('publicAddresses')]
    public function aPublicAddressIsAccepted(string $ip): void
    {
        self::assertTrue(DefaultDestinationGuard::isPublic($ip));
        self::assertSame($ip, (new DefaultDestinationGuard())->pin($ip, 'http://' . $ip . '/'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function publicAddresses(): iterable
    {
        foreach (['8.8.8.8', '93.184.216.34', '100.63.255.255', '100.128.0.1', '172.15.255.255', '172.32.0.1', '192.167.255.255', '169.253.255.255', '126.255.255.255', '128.0.0.1', '223.255.255.255', '2606:4700:4700::1111', '2a00:1450:4001::200e'] as $ip) {
            yield $ip => [$ip];
        }
    }

    #[Test]
    #[DataProvider('blocked')]
    public function pinRefusesABlockedLiteralAndAConnectionToIt(string $ip): void
    {
        $guard = new DefaultDestinationGuard();

        try {
            $guard->pin($ip, 'http://x/');
            self::fail('pin() must refuse ' . $ip);
        } catch (TransportExceptionInterface) {
            // expected
        }

        $this->expectException(TransportExceptionInterface::class);
        $guard->assertConnected($ip, 'http://x/');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blocked(): iterable
    {
        foreach (['0.0.0.0', '0.1.2.3', '10.255.255.255', '100.64.0.1', '100.127.255.255', '127.0.0.1', '127.255.255.255', '169.254.169.254', '172.16.0.1', '172.31.255.255', '192.168.1.1', '192.0.0.1', '198.18.0.1', '198.19.255.255', '224.0.0.1', '240.0.0.1', '255.255.255.255', '100.100.100.200'] as $ip) {
            yield 'v4 ' . $ip => [$ip];
        }

        foreach (['::', '::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1', '::ffff:a00:1', '::127.0.0.1', 'fc00::1', 'fdff::1', 'fd00:ec2::254', 'fe80::1', 'febf::1', 'ff02::1', '64:ff9b::7f00:1', '2002:7f00:1::', '2001:db8::1', '2001::1'] as $ip) {
            yield 'v6 ' . $ip => [$ip];
        }
    }

    #[Test]
    #[DataProvider('ambiguousNumericHosts')]
    public function aNonCanonicalNumericHostIsRefusedWithoutAskingDns(string $host): void
    {
        $guard = new DefaultDestinationGuard(static fn (): array => self::fail('DNS must not be asked for a numeric host.'));

        $this->expectException(TransportExceptionInterface::class);

        $guard->pin($host, 'http://' . $host . '/');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ambiguousNumericHosts(): iterable
    {
        foreach (['2130706433', '0177.0.0.1', '0x7f000001', '0x7f.0.0.1', '127.1', '127.0.1', '017700000001', '3232235777', '0', '08.8.8.8'] as $host) {
            yield $host => [$host];
        }
    }

    #[Test]
    public function aNameIsRefusedWhenAnyAnswerIsPrivate(): void
    {
        $guard = new DefaultDestinationGuard(static fn (): array => ['93.184.216.34', '10.0.0.1']);

        $this->expectException(TransportExceptionInterface::class);

        $guard->pin('mixed.example', 'http://mixed.example/');
    }

    #[Test]
    public function aNameThatResolvesToPrivateIsRefused(): void
    {
        $guard = new DefaultDestinationGuard(static fn (): string => '127.0.0.1');

        $this->expectException(TransportExceptionInterface::class);

        $guard->pin('rebinder.example', 'http://rebinder.example/');
    }

    #[Test]
    public function aNameThatDoesNotResolveIsRefused(): void
    {
        $guard = new DefaultDestinationGuard(static fn (): array => []);

        $this->expectException(TransportExceptionInterface::class);

        $guard->pin('nowhere.example', 'http://nowhere.example/');
    }

    #[Test]
    public function aPublicNameIsPinnedToItsFirstAddress(): void
    {
        $guard = new DefaultDestinationGuard(static fn (): array => ['93.184.216.34', '93.184.216.35']);

        self::assertSame('93.184.216.34', $guard->pin('example.test', 'http://example.test/'));
    }

    #[Test]
    public function aBracketedIpv6LiteralAndATrailingDotAreNormalised(): void
    {
        $guard = new DefaultDestinationGuard(static fn (): array => ['93.184.216.34']);

        self::assertSame('2606:4700:4700::1111', $guard->pin('[2606:4700:4700::1111]', 'http://x/'));
        self::assertSame('93.184.216.34', $guard->pin('example.test.', 'http://example.test./'));
    }

    #[Test]
    public function aZoneIdAndAnEmptyHostAreRefused(): void
    {
        $guard = new DefaultDestinationGuard(static fn (): array => ['93.184.216.34']);

        foreach (['fe80::1%eth0', ''] as $host) {
            try {
                $guard->pin($host, 'http://x/');
                self::fail('"' . $host . '" must be refused.');
            } catch (TransportExceptionInterface) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function aConnectedAddressThatIsNotAnIpIsRefused(): void
    {
        $this->expectException(TransportExceptionInterface::class);

        (new DefaultDestinationGuard())->assertConnected('not-an-ip', 'http://x/');
    }
}
