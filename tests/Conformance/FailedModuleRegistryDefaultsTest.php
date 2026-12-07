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

use Middag\Framework\Kernel\Conformance\FailedModuleRegistryConformanceTestCase;
use Middag\Framework\Kernel\Contract\FailedModuleRegistryInterface;
use Middag\Framework\Tests\Conformance\Fixture\InMemoryFailedModuleRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The failed-module registry kit run against a request-scoped registry, as a
 * host keeps one; the framework ships no implementation.
 *
 * @internal
 */
#[CoversNothing]
final class FailedModuleRegistryDefaultsTest extends FailedModuleRegistryConformanceTestCase
{
    protected function createRegistry(): FailedModuleRegistryInterface
    {
        return new InMemoryFailedModuleRegistry();
    }
}
