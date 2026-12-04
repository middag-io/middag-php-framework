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

use Middag\Framework\Http\Security\Conformance\UnknownCapabilityDeniesConformanceTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The access conformance kit run against the standalone ports.
 *
 * @internal
 */
#[CoversNothing]
final class UnknownCapabilityDeniesTest extends UnknownCapabilityDeniesConformanceTestCase
{
    use StandaloneAccessPorts;
}
