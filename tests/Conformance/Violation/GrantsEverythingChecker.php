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

use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;

/**
 * A capability checker that fails open: every requirement is granted.
 *
 * @internal
 */
final readonly class GrantsEverythingChecker implements CapabilityCheckerInterface
{
    public function isGranted(CapabilityRequirement $requirement): bool
    {
        return true;
    }
}
