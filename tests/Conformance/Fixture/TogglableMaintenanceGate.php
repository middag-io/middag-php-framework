<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Fixture;

use Middag\Framework\Kernel\Contract\MaintenanceGateInterface;

/**
 * A maintenance gate over a flag file, so a test can put "the host" in and out
 * of maintenance the way an upgrade does.
 *
 * @internal
 */
final readonly class TogglableMaintenanceGate implements MaintenanceGateInterface
{
    public function __construct(private string $flagFile) {}

    public function isUnderMaintenance(): bool
    {
        return is_file($this->flagFile);
    }
}
