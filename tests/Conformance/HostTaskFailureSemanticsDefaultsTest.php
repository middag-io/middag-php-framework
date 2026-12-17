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

use Middag\Framework\Bus\Conformance\HostTaskFailureSemanticsConformanceTestCase;

/**
 * The task kit run against the reference host task of the framework
 * (`tests/Fixture/HostQueue`). Moodle and WordPress extend the same kit over
 * their own task classes.
 *
 * @internal
 */
final class HostTaskFailureSemanticsDefaultsTest extends HostTaskFailureSemanticsConformanceTestCase
{
    use ReferenceHostTaskPorts;
}
