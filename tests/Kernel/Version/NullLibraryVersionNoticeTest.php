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
use Middag\Framework\Kernel\Version\NullLibraryVersionNotice;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The standalone notice channel reports each fingerprint once per instance.
 *
 * @internal
 */
#[CoversClass(NullLibraryVersionNotice::class)]
final class NullLibraryVersionNoticeTest extends TestCase
{
    #[Test]
    public function notifyIsTrueOncePerFingerprint(): void
    {
        $notice = new NullLibraryVersionNotice();
        $first = LibraryVersionMismatch::mismatch('acme/a', 'middag-io/framework', '2.1.0.0', '2.0.0.0', 'acme/b', '/srv/b/vendor');
        $other = LibraryVersionMismatch::mismatch('acme/a', 'middag-io/ui', '1.1.0.0', '1.0.0.0', 'acme/b', '/srv/b/vendor');

        self::assertTrue($notice->notify($first));
        self::assertFalse($notice->notify($first), 'a standing result is reported once');
        self::assertTrue($notice->notify($other), 'a different mismatch is still new');
        self::assertFalse($notice->notify($other));
    }

    #[Test]
    public function anEqualResultBuiltAgainCountsAsSeen(): void
    {
        $notice = new NullLibraryVersionNotice();

        self::assertTrue($notice->notify(LibraryVersionMismatch::unverifiable('acme/a', 'metadata unreadable')));
        self::assertFalse($notice->notify(LibraryVersionMismatch::unverifiable('acme/a', 'metadata unreadable')), 'keyed on the fingerprint, not the object');
        self::assertTrue($notice->notify(LibraryVersionMismatch::unverifiable('acme/a', 'version unparsable')));
    }

    #[Test]
    public function aNewChannelHasSeenNothing(): void
    {
        $result = LibraryVersionMismatch::unverifiable('acme/a', 'metadata unreadable');
        (new NullLibraryVersionNotice())->notify($result);

        self::assertTrue((new NullLibraryVersionNotice())->notify($result));
    }
}
