<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database\Conformance;

use Middag\Framework\Database\Contract\VersionTrackerInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The version tracker conformance kit (FW-024): every host that stores the
 * installed schema version through its own {@see VersionTrackerInterface}
 * extends this class and supplies trackers over one store.
 *
 * `createTracker()` returns a new instance on each call, and every instance
 * created during one test method reads and writes the same stored version. A
 * different test method gets a version that has never been written: a subclass
 * derives its tracker key from a value generated once per test instance.
 *
 * @api
 */
abstract class VersionTrackerConformanceTestCase extends TestCase
{
    #[Test]
    final public function theVersionIsZeroBeforeTheFirstSetVersion(): void
    {
        $this->assertSame(0, $this->createTracker()->getVersion());
    }

    #[Test]
    final public function aStoredVersionIsReadBackByANewTrackerInstance(): void
    {
        $this->createTracker()->setVersion(2026120401);

        $other = $this->createTracker();

        $this->assertSame(2026120401, $other->getVersion());
    }

    #[Test]
    final public function aLowerVersionCanBeStored(): void
    {
        $tracker = $this->createTracker();

        $tracker->setVersion(10);
        $tracker->setVersion(3);

        $this->assertSame(3, $tracker->getVersion());
        $this->assertSame(3, $this->createTracker()->getVersion());
    }

    abstract protected function createTracker(): VersionTrackerInterface;
}
