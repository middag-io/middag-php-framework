<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Kernel\Conformance\MaintenanceGateConformanceTestCase;
use Middag\Framework\Kernel\Contract\MaintenanceGateInterface;
use Middag\Framework\Tests\Conformance\Fixture\TogglableMaintenanceGate;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The maintenance gate kit run against a gate over a flag file. The standalone
 * default, `NullMaintenanceGate`, is never under maintenance by definition, so
 * it cannot take part in the clause that enters it.
 *
 * @internal
 */
#[CoversNothing]
final class MaintenanceGateDefaultsTest extends MaintenanceGateConformanceTestCase
{
    private string $flag = '';

    protected function setUp(): void
    {
        $this->flag = sys_get_temp_dir() . '/mfw-kit-maintenance-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $this->leaveMaintenance();
    }

    protected function createGate(): MaintenanceGateInterface
    {
        return new TogglableMaintenanceGate($this->flag);
    }

    protected function enterMaintenance(): void
    {
        touch($this->flag);
    }

    protected function leaveMaintenance(): void
    {
        if (is_file($this->flag)) {
            unlink($this->flag);
        }
    }
}
