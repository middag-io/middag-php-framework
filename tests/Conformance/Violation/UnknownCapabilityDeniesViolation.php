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

use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Security\Conformance\UnknownCapabilityDeniesConformanceTestCase;
use Middag\Framework\Tests\Conformance\StandaloneAccessPorts;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * A host whose checker grants a capability it does not know.
 *
 * @internal
 */
#[CoversNothing]
final class UnknownCapabilityDeniesViolation extends UnknownCapabilityDeniesConformanceTestCase implements ViolatesTheKit
{
    use StandaloneAccessPorts;

    public static function brokenClauses(): array
    {
        return ['aCapabilityTheHostDoesNotKnowIsDenied'];
    }

    protected function capabilityChecker(): CapabilityCheckerInterface
    {
        return new GrantsEverythingChecker();
    }
}
