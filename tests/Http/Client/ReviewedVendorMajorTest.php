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

use Composer\InstalledVersions;
use Middag\Framework\Http\Client\GuardedHttpClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The redirect loop of `GuardedHttpClient` copies Symfony's behaviour, so a
 * new major of `symfony/http-client` needs a review of that loop before it is
 * listed.
 *
 * @internal
 */
#[CoversClass(GuardedHttpClient::class)]
final class ReviewedVendorMajorTest extends TestCase
{
    #[Test]
    public function theInstalledHttpClientMajorIsInTheReviewedList(): void
    {
        $version = InstalledVersions::getVersion('symfony/http-client');
        self::assertIsString($version);
        $major = (int) ltrim($version, 'v');

        self::assertContains(
            $major,
            GuardedHttpClient::REVIEWED_MAJORS,
            \sprintf('symfony/http-client %s is not reviewed: compare its redirect loop with GuardedHttpClient, then add the major to REVIEWED_MAJORS.', $version),
        );
    }
}
