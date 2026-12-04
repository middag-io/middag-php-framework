<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence;

use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Tests\Persistence\Fixture\Gadget;
use Middag\Framework\Tests\Persistence\Fixture\GadgetDatabase;
use Middag\Framework\Tests\Persistence\Fixture\ScopedGadget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FW-013 local scopes, mirroring Laravel's `callNamedScope()`/`callScope()`.
 *
 * @internal
 */
#[CoversClass(ModelQuery::class)]
final class LocalScopeTest extends TestCase
{
    protected function setUp(): void
    {
        Model::resetSlot();
        Model::setConnection(GadgetDatabase::create());
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function aLocalScopeRunsOnTheReceiverAndReturnsIt(): void
    {
        $query = ScopedGadget::query();

        self::assertSame($query, $query->active());
        self::assertSame(1, $query->count());
    }

    #[Test]
    public function aLocalScopeIsAlsoReachableStatically(): void
    {
        self::assertSame(1, ScopedGadget::active()->count());
    }

    #[Test]
    public function aLocalOrWhereIsGroupedAndCannotEscape(): void
    {
        // Without the group: tenant = 1 AND name = 'a' OR name = 'c' would return row c.
        $query = ScopedGadget::query()->withoutGlobalScopes()->where('active', 1)->namedEither('a', 'c');

        self::assertMatchesRegularExpression('/active.* AND \(.*name.* OR .*name.*\)/i', $query->toSql());
        self::assertSame(2, $query->count(), 'active rows named a or c');
    }

    #[Test]
    public function earlierConditionsWithAnOrAreGroupedToo(): void
    {
        $query = ScopedGadget::query()->withoutGlobalScopes()->where('name', 'b')->orWhere('name', 'c')->active();

        self::assertMatchesRegularExpression('/\(.*name.* OR .*name.*\) AND .*active/i', $query->toSql());
        self::assertSame(1, $query->count(), '(b or c) and active: only c');
    }

    #[Test]
    public function newQueryNeverAppliesALocalScope(): void
    {
        self::assertSame(4, (new Gadget())->newQuery()->count());
        self::assertSame(2, (new ScopedGadget())->newQuery()->count(), 'only the global scope');
    }
}
