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

use Middag\Framework\Tests\Conformance\KitDetectsViolationsTest;

/**
 * A deliberately wrong host for one conformance kit class. The file name ends
 * in `Violation`, so the normal test run does not collect it:
 * {@see KitDetectsViolationsTest} runs these
 * classes in a child PHPUnit process and expects the named clauses to fail.
 *
 * @internal
 */
interface ViolatesTheKit
{
    /**
     * @return list<string> the kit clauses (test method names) that must fail against this host
     */
    public static function brokenClauses(): array;
}
