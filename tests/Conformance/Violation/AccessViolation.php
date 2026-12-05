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
use Middag\Framework\Http\Security\Conformance\AccessConformanceTestCase;
use Middag\Framework\Tests\Conformance\StandaloneAccessPorts;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * A host whose capability checker grants every requirement.
 *
 * @internal
 */
#[CoversNothing]
final class AccessViolation extends AccessConformanceTestCase implements ViolatesTheKit
{
    use StandaloneAccessPorts;

    public static function brokenClauses(): array
    {
        return ['anAuthenticatedCallerWithoutTheCapabilityIsDenied', 'everyRequirementMustBeGranted'];
    }

    protected function capabilityChecker(): CapabilityCheckerInterface
    {
        return new GrantsEverythingChecker();
    }
}
