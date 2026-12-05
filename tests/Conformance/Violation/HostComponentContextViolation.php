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

use Middag\Framework\Kernel\Conformance\HostComponentContextConformanceTestCase;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Tests\Conformance\Fixture\FixtureHostComponentContext;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * A host context with no component name and a base path that does not exist.
 *
 * @internal
 */
#[CoversNothing]
final class HostComponentContextViolation extends HostComponentContextConformanceTestCase implements ViolatesTheKit
{
    public static function brokenClauses(): array
    {
        return ['theComponentNameIsNotEmpty', 'theBasePathIsNullOrAnExistingAbsoluteDirectory'];
    }

    protected function createContext(): HostComponentContextInterface
    {
        return new FixtureHostComponentContext('', '1.0.0', '/no/such/directory');
    }
}
