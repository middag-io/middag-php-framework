<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Contract;

use Middag\Framework\Kernel\Contract\FailedModuleRegistryInterface;
use Middag\Framework\Tests\Kernel\Contract\Fixture\InMemoryFailedModuleRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The contract of `FailedModuleRegistryInterface` on a host-like registry: a
 * registered slug is reported by has(), and all() keys every failure by slug
 * with its exception, distribution, message and timestamp.
 *
 * @internal
 */
#[CoversNothing]
final class FailedModuleRegistryContractTest extends TestCase
{
    #[Test]
    public function aRegisteredSlugIsReportedAndOthersAreNot(): void
    {
        $registry = $this->registry();

        $registry->register('billing', new RuntimeException('boom'), 'premium');

        self::assertTrue($registry->has('billing'));
        self::assertFalse($registry->has('reports'));
    }

    #[Test]
    public function allKeysEachFailureBySlugWithTheDocumentedShape(): void
    {
        $registry = $this->registry();
        $exception = new RuntimeException('boom');
        $before = time();

        $registry->register('billing', $exception, 'premium');
        $registry->register('reports', new RuntimeException('bang'), 'core');

        $all = $registry->all();
        self::assertSame(['billing', 'reports'], array_keys($all));
        self::assertSame(['exception', 'distribution', 'message', 'timestamp'], array_keys($all['billing']));
        self::assertSame($exception, $all['billing']['exception']);
        self::assertSame('premium', $all['billing']['distribution']);
        self::assertSame('boom', $all['billing']['message']);
        self::assertGreaterThanOrEqual($before, $all['billing']['timestamp']);
    }

    #[Test]
    public function aNewRegistryIsEmpty(): void
    {
        self::assertSame([], $this->registry()->all());
    }

    private function registry(): FailedModuleRegistryInterface
    {
        return new InMemoryFailedModuleRegistry();
    }
}
