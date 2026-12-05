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

use Middag\Framework\Kernel\Conformance\BootstrapConformanceTestCase;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Tests\Conformance\Fixture\FixtureBootstrap;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The bootstrap kit run against a neutral reference bootstrap: the framework
 * ships none, each host and the standalone shell write their own.
 *
 * @internal
 */
#[CoversNothing]
final class BootstrapDefaultsTest extends BootstrapConformanceTestCase
{
    protected function createBootstrap(): BootstrapInterface
    {
        return new FixtureBootstrap();
    }
}
