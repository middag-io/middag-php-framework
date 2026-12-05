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

use Middag\Framework\Kernel\Bootstrap\NullMaintenanceGate;
use Middag\Framework\Kernel\Conformance\MaintenanceGateConformanceTestCase;
use Middag\Framework\Kernel\Contract\MaintenanceGateInterface;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * A host gate that never sees the maintenance state.
 *
 * @internal
 */
#[CoversNothing]
final class MaintenanceGateViolation extends MaintenanceGateConformanceTestCase implements ViolatesTheKit
{
    public static function brokenClauses(): array
    {
        return ['theGateReportsMaintenanceWhileTheHostIsInIt'];
    }

    protected function createGate(): MaintenanceGateInterface
    {
        return new NullMaintenanceGate();
    }

    protected function enterMaintenance(): void {}

    protected function leaveMaintenance(): void {}
}
