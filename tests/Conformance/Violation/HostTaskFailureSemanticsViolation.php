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

use Middag\Framework\Bus\Conformance\HostTaskFailureSemanticsConformanceTestCase;
use Middag\Framework\Tests\Conformance\ReferenceHostTaskPorts;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * A host task over a queue that accepts every write, whatever the host does:
 * the task cannot see a failed retry or failure send.
 *
 * @internal
 */
#[CoversNothing]
final class HostTaskFailureSemanticsViolation extends HostTaskFailureSemanticsConformanceTestCase implements ViolatesTheKit
{
    use ReferenceHostTaskPorts;

    public static function brokenClauses(): array
    {
        return ['aFailingRetrySendRethrowsAndLeavesTheOriginalUnacknowledged', 'aFailingFailureSendRethrowsAndLeavesTheOriginalUnacknowledged'];
    }

    protected function failQueueWrites(): void
    {
        // The host cannot break its queue: the writes keep working.
    }
}
