<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Version;

use Middag\Framework\Kernel\Version\LibraryVersionMismatch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The guard result: its factories and the fingerprint a notice channel keys on.
 *
 * @internal
 */
#[CoversClass(LibraryVersionMismatch::class)]
final class LibraryVersionMismatchTest extends TestCase
{
    #[Test]
    public function mismatchCarriesEveryFieldAndIsNotUnverifiable(): void
    {
        $result = LibraryVersionMismatch::mismatch('acme/a', 'middag-io/framework', '2.1.0.0', '2.0.0.0', 'acme/b', '/srv/b/vendor');

        self::assertSame(LibraryVersionMismatch::KIND_MISMATCH, $result->kind);
        self::assertSame('mismatch', LibraryVersionMismatch::KIND_MISMATCH);
        self::assertFalse($result->isUnverifiable());
        self::assertSame('acme/a', $result->component);
        self::assertSame('middag-io/framework', $result->package);
        self::assertSame('2.1.0.0', $result->expected);
        self::assertSame('2.0.0.0', $result->found);
        self::assertSame('acme/b', $result->lowerComponent);
        self::assertSame('/srv/b/vendor', $result->otherVendorDir);
        self::assertNull($result->reason);
    }

    #[Test]
    public function unverifiableCarriesOnlyComponentAndReason(): void
    {
        $result = LibraryVersionMismatch::unverifiable('acme/a', 'metadata unreadable');

        self::assertSame(LibraryVersionMismatch::KIND_UNVERIFIABLE, $result->kind);
        self::assertSame('unverifiable', LibraryVersionMismatch::KIND_UNVERIFIABLE);
        self::assertTrue($result->isUnverifiable());
        self::assertSame('acme/a', $result->component);
        self::assertSame('metadata unreadable', $result->reason);
        self::assertNull($result->package);
        self::assertNull($result->expected);
        self::assertNull($result->found);
        self::assertNull($result->lowerComponent);
        self::assertNull($result->otherVendorDir);
    }

    #[Test]
    public function theSameInputsGiveTheSameFingerprint(): void
    {
        $one = LibraryVersionMismatch::mismatch('acme/a', 'middag-io/framework', '2.1.0.0', '2.0.0.0', 'acme/b', '/srv/b/vendor');
        $two = LibraryVersionMismatch::mismatch('acme/a', 'middag-io/framework', '2.1.0.0', '2.0.0.0', 'acme/b', '/srv/b/vendor');

        self::assertSame($one->fingerprint(), $two->fingerprint());
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $one->fingerprint());
    }

    #[Test]
    public function theFingerprintChangesWithComponentPackageAndEitherVersion(): void
    {
        $base = LibraryVersionMismatch::mismatch('acme/a', 'middag-io/framework', '2.1.0.0', '2.0.0.0', 'acme/b', '/srv/b/vendor')->fingerprint();

        self::assertNotSame($base, LibraryVersionMismatch::mismatch('acme/c', 'middag-io/framework', '2.1.0.0', '2.0.0.0', 'acme/b', '/srv/b/vendor')->fingerprint());
        self::assertNotSame($base, LibraryVersionMismatch::mismatch('acme/a', 'middag-io/ui', '2.1.0.0', '2.0.0.0', 'acme/b', '/srv/b/vendor')->fingerprint());
        self::assertNotSame($base, LibraryVersionMismatch::mismatch('acme/a', 'middag-io/framework', '2.2.0.0', '2.0.0.0', 'acme/b', '/srv/b/vendor')->fingerprint());
        self::assertNotSame($base, LibraryVersionMismatch::mismatch('acme/a', 'middag-io/framework', '2.1.0.0', '1.9.0.0', 'acme/b', '/srv/b/vendor')->fingerprint());
    }

    #[Test]
    public function theLowerComponentAndTheOtherVendorDirDoNotChangeTheFingerprint(): void
    {
        $base = LibraryVersionMismatch::mismatch('acme/a', 'middag-io/framework', '2.1.0.0', '2.0.0.0', 'acme/b', '/srv/b/vendor')->fingerprint();

        self::assertSame($base, LibraryVersionMismatch::mismatch('acme/a', 'middag-io/framework', '2.1.0.0', '2.0.0.0', null, '/srv/b/vendor')->fingerprint());
        self::assertSame($base, LibraryVersionMismatch::mismatch('acme/a', 'middag-io/framework', '2.1.0.0', '2.0.0.0', 'acme/b', '/srv/other/vendor')->fingerprint());
    }

    #[Test]
    public function anUnverifiableFingerprintIsKeyedOnComponentAndReason(): void
    {
        $base = LibraryVersionMismatch::unverifiable('acme/a', 'metadata unreadable')->fingerprint();

        self::assertSame($base, LibraryVersionMismatch::unverifiable('acme/a', 'metadata unreadable')->fingerprint());
        self::assertNotSame($base, LibraryVersionMismatch::unverifiable('acme/c', 'metadata unreadable')->fingerprint());
        self::assertNotSame($base, LibraryVersionMismatch::unverifiable('acme/a', 'version unparsable')->fingerprint());
    }

    #[Test]
    public function aMismatchAndAnUnverifiableNeverShareAFingerprint(): void
    {
        // Same strings in the shared positions: the kind keeps them apart.
        $mismatch = LibraryVersionMismatch::mismatch('acme/a', 'x', '', '', null, '/srv/b/vendor');
        $unverifiable = LibraryVersionMismatch::unverifiable('acme/a', 'x');

        self::assertNotSame($mismatch->fingerprint(), $unverifiable->fingerprint());
    }
}
