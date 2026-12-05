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

use Middag\Framework\Kernel\Conformance\HostComponentContextConformanceTestCase;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Tests\Conformance\Fixture\FixtureHostComponentContext;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The host component context kit run against a neutral reference context: the
 * framework ships no implementation, a host injects its own.
 *
 * @internal
 */
#[CoversNothing]
final class HostComponentContextDefaultsTest extends HostComponentContextConformanceTestCase
{
    protected function createContext(): HostComponentContextInterface
    {
        return new FixtureHostComponentContext();
    }
}
