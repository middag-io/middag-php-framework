<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Conformance;

use Middag\Framework\Kernel\Contract\MaintenanceGateInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The maintenance gate conformance kit (FW-024): every host that reports its
 * own maintenance state through a {@see MaintenanceGateInterface} extends this
 * class and supplies a gate plus the two switches that put the host in and out
 * of maintenance.
 *
 * A clause that enters maintenance always leaves it again, also on failure.
 *
 * @api
 */
abstract class MaintenanceGateConformanceTestCase extends TestCase
{
    #[Test]
    final public function theGateIsOpenInTheNormalState(): void
    {
        $this->leaveMaintenance();

        $this->assertFalse($this->createGate()->isUnderMaintenance());
    }

    #[Test]
    final public function theGateReportsMaintenanceWhileTheHostIsInIt(): void
    {
        $gate = $this->createGate();

        $this->enterMaintenance();

        try {
            $this->assertTrue($gate->isUnderMaintenance());
        } finally {
            $this->leaveMaintenance();
        }
    }

    #[Test]
    final public function theGateOpensAgainWhenTheHostLeavesMaintenance(): void
    {
        $gate = $this->createGate();

        $this->enterMaintenance();
        $this->leaveMaintenance();

        $this->assertFalse($gate->isUnderMaintenance());
    }

    #[Test]
    final public function askingTwiceGivesTheSameAnswerAndDoesNotThrow(): void
    {
        $gate = $this->createGate();

        $this->assertSame($gate->isUnderMaintenance(), $gate->isUnderMaintenance());
    }

    abstract protected function createGate(): MaintenanceGateInterface;

    /**
     * Put the host in maintenance (an upgrade running, an install in progress).
     */
    abstract protected function enterMaintenance(): void;

    /**
     * Take the host out of maintenance. Safe to call when it is not in it.
     */
    abstract protected function leaveMaintenance(): void;
}
