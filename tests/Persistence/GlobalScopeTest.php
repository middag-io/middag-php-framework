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

use InvalidArgumentException;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Persistence\Relation\HasMany;
use Middag\Framework\Tests\Persistence\Fixture\Gadget;
use Middag\Framework\Tests\Persistence\Fixture\GadgetDatabase;
use Middag\Framework\Tests\Persistence\Fixture\ScopedGadget;
use Middag\Framework\Tests\Persistence\Fixture\TenantScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FW-013 global scopes, mirroring Laravel's `Eloquent\Builder::applyScopes()`.
 *
 * @internal
 */
#[CoversClass(ModelQuery::class)]
#[CoversClass(Model::class)]
final class GlobalScopeTest extends TestCase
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
    public function theScopeAppliesOnEveryTerminal(): void
    {
        self::assertCount(2, ScopedGadget::query()->get());
        self::assertSame('a', ScopedGadget::query()->orderBy('id')->first()->name);
        self::assertSame(2, ScopedGadget::query()->count());
        self::assertTrue(ScopedGadget::query()->exists());
        self::assertSame(2, ScopedGadget::query()->paginate(1, 10)->total());
        self::assertSame(['a', 'b'], ScopedGadget::query()->orderBy('id')->pluck('name'));
        self::assertNull(ScopedGadget::find(3), 'a row of another tenant is not found');
        self::assertSame([2], $this->chunkSizes());
        self::assertMatchesRegularExpression('/tenant/i', ScopedGadget::query()->toSql());
    }

    #[Test]
    public function massUpdateAndDeleteAreScoped(): void
    {
        self::assertSame(2, ScopedGadget::query()->updateAll(['active' => 0]));
        self::assertSame(2, ScopedGadget::query()->withoutGlobalScopes()->where('tenant', 2)->count(), 'tenant 2 untouched');
        self::assertSame(2, ScopedGadget::query()->deleteAll());
        self::assertSame(2, ScopedGadget::query()->withoutGlobalScopes()->count(), 'only tenant 2 is left');
    }

    #[Test]
    public function withoutGlobalScopeRemovesItByClassOrByIdentifier(): void
    {
        self::assertSame(4, ScopedGadget::query()->withoutGlobalScope(TenantScope::class)->count());
        self::assertSame(4, ScopedGadget::query()->withoutGlobalScope(new TenantScope())->count());
        self::assertSame(4, ScopedGadget::query()->withoutGlobalScopes()->count());
        self::assertSame(4, ScopedGadget::query()->withoutGlobalScopes([TenantScope::class])->count());
    }

    #[Test]
    public function aQueryIsReusableBecauseTheScopeAppliesOnAClone(): void
    {
        $query = ScopedGadget::query();
        $sqlBefore = $query->toBuilder()->toSql();

        $query->count();
        $query->get();

        self::assertSame($sqlBefore, $query->toBuilder()->toSql());
        self::assertSame(2, $query->count());
    }

    #[Test]
    public function scopeConditionsAreGrouped(): void
    {
        $sql = ScopedGadget::query()->where('name', 'a')->orWhere('name', 'c')->toSql();

        self::assertMatchesRegularExpression('/\(.*name.* OR .*name.*\) AND .*tenant/i', $sql);
        self::assertSame(1, ScopedGadget::query()->where('name', 'a')->orWhere('name', 'c')->count(), 'the or cannot reach tenant 2 row c');
    }

    #[Test]
    public function entryPoints(): void
    {
        $model = new ScopedGadget();

        self::assertSame(2, $model->newQuery()->count());
        self::assertSame(4, $model->newModelQuery()->count());
        self::assertSame(4, $model->newQueryWithoutScopes()->count());
    }

    #[Test]
    public function withAppliesToNewQueryAndNewQueryWithoutScopesOnly(): void
    {
        $model = new class extends Gadget {
            protected array $with = ['peers'];

            public function peers(): HasMany
            {
                return $this->hasMany(Gadget::class, 'tenant', 'tenant');
            }
        };

        self::assertTrue($model->newQuery()->first()?->relationLoaded('peers'));
        self::assertTrue($model->newQueryWithoutScopes()->first()?->relationLoaded('peers'));
        self::assertFalse($model->newModelQuery()->first()?->relationLoaded('peers'), 'the bare query has no $with');
    }

    #[Test]
    public function aClosureScopeNeedsAStringIdentifier(): void
    {
        ScopedGadget::addGlobalScope('active', static function (ModelQuery $query): void {
            $query->where('active', 1);
        });

        self::assertSame(1, ScopedGadget::query()->count());
        self::assertSame(2, ScopedGadget::query()->withoutGlobalScope('active')->count());

        $this->expectException(InvalidArgumentException::class);
        ScopedGadget::addGlobalScope(static fn (): null => null);
    }

    #[Test]
    public function withGlobalScopeAddsOneToASingleQuery(): void
    {
        $query = ScopedGadget::query()->withGlobalScope('inactive', static function (ModelQuery $q): void {
            $q->where('active', 0);
        });

        self::assertSame(1, $query->count());
        self::assertSame(2, ScopedGadget::query()->count(), 'the model registry is untouched');
    }

    /**
     * @return list<int>
     */
    private function chunkSizes(): array
    {
        $sizes = [];
        ScopedGadget::query()->chunk(10, static function ($models) use (&$sizes): void {
            $sizes[] = count($models);
        });

        return $sizes;
    }
}
