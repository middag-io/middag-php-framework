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

use Middag\Framework\Cache\Conformance\CacheAdapterConformanceTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * A host adapter that never persists: each instance has its own memory.
 *
 * @internal
 */
#[CoversNothing]
final class CacheAdapterViolation extends CacheAdapterConformanceTestCase implements ViolatesTheKit
{
    public static function brokenClauses(): array
    {
        return ['aValueSavedThroughOneInstanceIsReadThroughAnother'];
    }

    protected function createAdapter(): AdapterInterface
    {
        return new ArrayAdapter();
    }
}
