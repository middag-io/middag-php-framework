<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Conformance;

use Middag\Framework\Kernel\Contract\FailedModuleRegistryInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The failed-module registry conformance kit (FW-024): every host that keeps
 * the modules that failed in the boot cycle through a
 * {@see FailedModuleRegistryInterface} extends this class and supplies an
 * empty registry of a fresh boot cycle.
 *
 * It asserts the contract the boot-failure policy relies on: a registered slug
 * is reported by has() and no other is, and all() keys every failure by slug
 * with the exception, the distribution as given, the exception's message and
 * a Unix timestamp.
 *
 * @api
 */
abstract class FailedModuleRegistryConformanceTestCase extends TestCase
{
    #[Test]
    final public function aRegistryOfAFreshBootCycleIsEmpty(): void
    {
        $registry = $this->createRegistry();

        $this->assertSame([], $registry->all());
        $this->assertFalse($registry->has('kit_module'));
    }

    #[Test]
    final public function aRegisteredSlugIsReportedAndNoOther(): void
    {
        $registry = $this->createRegistry();

        $registry->register('kit_module', new RuntimeException('boom'), 'kit-tier');

        $this->assertTrue($registry->has('kit_module'));
        $this->assertFalse($registry->has('kit_other'));
    }

    #[Test]
    final public function allKeysEachFailureBySlugWithTheDocumentedShape(): void
    {
        $registry = $this->createRegistry();
        $exception = new RuntimeException('boom');
        $before = time();

        $registry->register('kit_module', $exception, 'kit-tier');
        $registry->register('kit_other', new RuntimeException('bang'), 'other-tier');

        $all = $registry->all();

        $this->assertSame(['kit_module', 'kit_other'], array_keys($all));
        $this->assertSame($exception, $all['kit_module']['exception']);
        $this->assertSame('kit-tier', $all['kit_module']['distribution'], 'the distribution is an opaque string, kept as given');
        $this->assertSame('boom', $all['kit_module']['message']);
        $this->assertSame('int', get_debug_type($all['kit_module']['timestamp']), 'the timestamp is a Unix time in seconds');
        $this->assertGreaterThanOrEqual($before, $all['kit_module']['timestamp']);
        $this->assertLessThanOrEqual(time() + 1, $all['kit_module']['timestamp']);
    }

    /**
     * An empty registry of a fresh boot cycle. Each call returns a new one.
     */
    abstract protected function createRegistry(): FailedModuleRegistryInterface;
}
