<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Database\Conformance\VersionTrackerConformanceTestCase;
use Middag\Framework\Database\Contract\VersionTrackerInterface;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * A host tracker that does not persist what it stores.
 *
 * @internal
 */
#[CoversNothing]
final class VersionTrackerViolation extends VersionTrackerConformanceTestCase implements ViolatesTheKit
{
    public static function brokenClauses(): array
    {
        return ['aStoredVersionIsReadBackByANewTrackerInstance'];
    }

    protected function createTracker(): VersionTrackerInterface
    {
        return new ForgetfulVersionTracker();
    }
}
