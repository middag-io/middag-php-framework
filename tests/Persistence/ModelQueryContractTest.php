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

use BadMethodCallException;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Collection;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Persistence\Query\Page;
use Middag\Framework\Persistence\Query\QueryBuilder;
use Middag\Framework\Tests\Persistence\Fixture\Gadget;
use Middag\Framework\Tests\Persistence\Fixture\GadgetDatabase;
use Middag\Framework\Tests\Persistence\Fixture\ScopedGadget;
use Middag\Framework\Tests\Persistence\Fixture\ShelfWriter;
use Middag\Framework\Tests\Persistence\Fixture\ShelvedBook;
use Middag\Framework\Tests\Persistence\Fixture\TenantScope;
use Middag\Framework\Tests\Tooling\ProvesMethod;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * One test per public method of {@see ModelQuery}, against Laravel's
 * `Eloquent\Builder` semantics (FW-013). The fixture rows are
 * (id, name, tenant, active): (1,a,1,1) (2,b,1,0) (3,c,2,1) (4,d,2,1).
 *
 * @internal
 */
#[CoversClass(ModelQuery::class)]
final class ModelQueryContractTest extends TestCase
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
    #[ProvesMethod(ModelQuery::class, '__construct')]
    #[ProvesMethod(ModelQuery::class, 'getModel')]
    public function constructBindsTheModelAndItsTable(): void
    {
        $query = new ModelQuery(new QueryBuilder('gadgets', (new Gadget())->resolveConnection()), new Gadget());

        self::assertInstanceOf(Gadget::class, $query->getModel());
        self::assertSame(4, $query->count());
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, '__call')]
    public function callDispatchesALocalScopeAndFailsOnAnUnknownOne(): void
    {
        self::assertSame(['a', 'c', 'd'], $this->names(ScopedGadget::query()->withoutGlobalScopes()->active()));

        $this->expectException(BadMethodCallException::class);
        Gadget::query()->noSuchScope();
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, '__clone')]
    public function cloneIsIndependent(): void
    {
        $base = Gadget::query()->where('tenant', 1);
        $copy = clone $base;
        $copy->where('active', 1);

        self::assertSame(2, $base->count());
        self::assertSame(1, $copy->count());
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'where')]
    #[ProvesMethod(ModelQuery::class, 'orWhere')]
    public function whereAndOrWhere(): void
    {
        self::assertSame(['b'], $this->names(Gadget::query()->where('name', 'b')));
        self::assertSame(['c', 'd'], $this->names(Gadget::query()->where('id', '>', 2)));
        self::assertSame(['a', 'd'], $this->names(Gadget::query()->where('name', 'a')->orWhere('name', 'd')));
        self::assertSame(['b'], $this->names(Gadget::query()->where(static function ($q): void {
            $q->where('tenant', 1)->where('active', 0);
        })));
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'whereIn')]
    #[ProvesMethod(ModelQuery::class, 'whereNotIn')]
    public function whereInAndNotIn(): void
    {
        self::assertSame(['a', 'c'], $this->names(Gadget::query()->whereIn('id', [1, 3])));
        self::assertSame(['b', 'd'], $this->names(Gadget::query()->whereNotIn('id', [1, 3])));
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'whereBetween')]
    public function whereBetweenIsInclusive(): void
    {
        self::assertSame(['b', 'c'], $this->names(Gadget::query()->whereBetween('id', 2, 3)));
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'whereNull')]
    #[ProvesMethod(ModelQuery::class, 'whereNotNull')]
    public function whereNullAndNotNull(): void
    {
        self::assertSame(0, Gadget::query()->whereNull('name')->count());
        self::assertSame(4, Gadget::query()->whereNotNull('name')->count());
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'orderBy')]
    #[ProvesMethod(ModelQuery::class, 'orderByDesc')]
    #[ProvesMethod(ModelQuery::class, 'latest')]
    #[ProvesMethod(ModelQuery::class, 'oldest')]
    public function orderings(): void
    {
        self::assertSame(['d', 'c', 'b', 'a'], array_values(Gadget::query()->orderBy('name', 'desc')->pluck('name')));
        self::assertSame(['d', 'c', 'b', 'a'], array_values(Gadget::query()->orderByDesc('id')->pluck('name')));
        self::assertSame('d', Gadget::query()->latest()->first()?->name);
        self::assertSame('a', Gadget::query()->oldest()->first()?->name);
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'limit')]
    #[ProvesMethod(ModelQuery::class, 'offset')]
    #[ProvesMethod(ModelQuery::class, 'forPage')]
    public function limitOffsetAndForPage(): void
    {
        self::assertSame(['a', 'b'], $this->names(Gadget::query()->limit(2)));
        self::assertSame(['c', 'd'], $this->names(Gadget::query()->limit(2)->offset(2)));
        self::assertSame(['c', 'd'], $this->names(Gadget::query()->forPage(2, 2)));
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'select')]
    public function selectNarrowsTheColumns(): void
    {
        $row = Gadget::query()->select('id', 'name')->orderBy('id')->first();

        self::assertSame(['id' => 1, 'name' => 'a'], $row?->getAttributes());
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'join')]
    #[ProvesMethod(ModelQuery::class, 'leftJoin')]
    public function joinsBuildTheirSql(): void
    {
        self::assertStringContainsString('INNER JOIN', strtoupper(Gadget::query()->join('orders', 'orders.id', '=', 'gadgets.id')->toSql()));
        self::assertStringContainsString('LEFT JOIN', strtoupper(Gadget::query()->leftJoin('orders', 'orders.id', '=', 'gadgets.id')->toSql()));
        self::assertSame(4, Gadget::query()->leftJoin('orders', 'orders.id', '=', 'gadgets.id')->count());
        self::assertSame(0, Gadget::query()->join('orders', 'orders.id', '=', 'gadgets.id')->count());
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'whereColumn')]
    #[ProvesMethod(ModelQuery::class, 'orWhereColumn')]
    public function whereColumnComparesTwoColumns(): void
    {
        self::assertSame(['a'], $this->names(Gadget::query()->whereColumn('id', 'tenant')));
        self::assertSame(['a', 'd'], $this->names(Gadget::query()->whereColumn('id', 'tenant')->orWhereColumn('id', '=', 'name')->orWhere('name', 'd')));
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'groupBy')]
    #[ProvesMethod(ModelQuery::class, 'having')]
    #[ProvesMethod(ModelQuery::class, 'orHaving')]
    public function groupByWithHaving(): void
    {
        $sql = Gadget::query()->select('tenant')->groupBy('tenant')->having('tenant', '>', 1)->orHaving('tenant', '=', 1)->toSql();

        self::assertStringContainsString('GROUP BY', strtoupper($sql));
        self::assertStringContainsString('HAVING', strtoupper($sql));
        self::assertCount(2, Gadget::query()->select('tenant')->groupBy('tenant')->get());
        self::assertCount(1, Gadget::query()->select('tenant')->groupBy('tenant')->having('tenant', '>', 1)->get());
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'withGlobalScope')]
    #[ProvesMethod(ModelQuery::class, 'withoutGlobalScope')]
    #[ProvesMethod(ModelQuery::class, 'withoutGlobalScopes')]
    public function globalScopesOnAQuery(): void
    {
        self::assertSame(2, ScopedGadget::query()->count());
        self::assertSame(4, ScopedGadget::query()->withoutGlobalScopes()->count());
        self::assertSame(4, ScopedGadget::query()->withoutGlobalScope(TenantScope::class)->count());

        $only = Gadget::query()->withGlobalScope('t2', static function (ModelQuery $q): void {
            $q->where('tenant', 2);
        });
        self::assertSame(2, $only->count());
        self::assertSame(4, $only->withoutGlobalScope('t2')->count());
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'get')]
    public function getReturnsACollectionOfModels(): void
    {
        $all = Gadget::query()->get();

        self::assertInstanceOf(Collection::class, $all);
        self::assertContainsOnlyInstancesOf(Gadget::class, $all);
        self::assertCount(4, $all);
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'first')]
    #[ProvesMethod(ModelQuery::class, 'find')]
    public function firstAndFind(): void
    {
        self::assertSame('c', Gadget::query()->where('tenant', 2)->orderBy('id')->first()?->name);
        self::assertNull(Gadget::query()->where('tenant', 9)->first());
        self::assertSame('b', Gadget::query()->find(2)?->name);
        self::assertNull(Gadget::query()->find(99));
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'paginate')]
    public function paginateReturnsAPage(): void
    {
        $page = Gadget::query()->orderBy('id')->paginate(2, 3);

        self::assertInstanceOf(Page::class, $page);
        self::assertSame(4, $page->total());
        self::assertCount(1, $page->items());
        self::assertSame('d', $page->items()[0]->name);
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'count')]
    #[ProvesMethod(ModelQuery::class, 'sum')]
    #[ProvesMethod(ModelQuery::class, 'avg')]
    #[ProvesMethod(ModelQuery::class, 'min')]
    #[ProvesMethod(ModelQuery::class, 'max')]
    public function aggregates(): void
    {
        self::assertSame(4, Gadget::query()->count());
        self::assertEquals(10, Gadget::query()->sum('id'));
        self::assertEquals(2.5, Gadget::query()->avg('id'));
        self::assertEquals(1, Gadget::query()->min('id'));
        self::assertEquals(4, Gadget::query()->max('id'));
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'cursor')]
    #[ProvesMethod(ModelQuery::class, 'lazy')]
    #[ProvesMethod(ModelQuery::class, 'chunk')]
    public function streamingTerminalsHydrateModels(): void
    {
        $viaCursor = [];
        foreach (Gadget::query()->orderBy('id')->cursor() as $gadget) {
            $viaCursor[] = $gadget->name;
        }
        $viaLazy = [];
        foreach (Gadget::query()->orderBy('id')->lazy(3) as $gadget) {
            $viaLazy[] = $gadget->name;
        }
        $sizes = [];
        $finished = Gadget::query()->orderBy('id')->chunk(3, static function (Collection $chunk) use (&$sizes): void {
            $sizes[] = count($chunk);
        });

        self::assertSame(['a', 'b', 'c', 'd'], $viaCursor);
        self::assertSame(['a', 'b', 'c', 'd'], $viaLazy);
        self::assertSame([3, 1], $sizes);
        self::assertTrue($finished);
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'exists')]
    #[ProvesMethod(ModelQuery::class, 'value')]
    #[ProvesMethod(ModelQuery::class, 'pluck')]
    public function existsValueAndPluck(): void
    {
        self::assertTrue(Gadget::query()->where('name', 'a')->exists());
        self::assertFalse(Gadget::query()->where('name', 'zz')->exists());
        self::assertSame('b', Gadget::query()->where('id', 2)->value('name'));
        self::assertSame(['a', 'b', 'c', 'd'], array_values(Gadget::query()->orderBy('id')->pluck('name')));
        self::assertSame([1 => 'a', 2 => 'b'], Gadget::query()->where('tenant', 1)->orderBy('id')->pluck('name', 'id'));
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'update')]
    #[ProvesMethod(ModelQuery::class, 'delete')]
    public function massUpdateAndDeleteReturnTheAffectedRows(): void
    {
        self::assertSame(2, Gadget::query()->where('tenant', 2)->update(['active' => 0]));
        self::assertSame(1, Gadget::query()->where('active', 1)->count());

        self::assertSame(2, Gadget::query()->where('tenant', 2)->delete());
        self::assertSame(2, Gadget::query()->count());
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'updateAll')]
    #[ProvesMethod(ModelQuery::class, 'deleteAll')]
    public function updateAllAndDeleteAllReachEveryRowOfTheQuery(): void
    {
        self::assertSame(4, Gadget::query()->updateAll(['active' => 0]));
        self::assertSame(0, Gadget::query()->where('active', 1)->count());

        self::assertSame(2, Gadget::query()->where('tenant', 2)->deleteAll(), 'A condition still applies.');
        self::assertSame(2, Gadget::query()->deleteAll());
        self::assertSame(0, Gadget::query()->count());
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'toSql')]
    #[ProvesMethod(ModelQuery::class, 'toBuilder')]
    public function toSqlAndToBuilderShowTheScopedQuery(): void
    {
        $query = ScopedGadget::query()->where('name', 'a');

        self::assertStringContainsString('"tenant" = ?', $query->toSql());
        self::assertInstanceOf(QueryBuilder::class, $query->toBuilder());
        self::assertSame($query->toSql(), $query->toBuilder()->toSql());
    }

    #[Test]
    #[ProvesMethod(ModelQuery::class, 'with')]
    #[ProvesMethod(ModelQuery::class, 'eagerLoadRelations')]
    public function withEagerLoadsInOneExtraQuery(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE writers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $pdo->exec('CREATE TABLE books (id INTEGER PRIMARY KEY AUTOINCREMENT, writer_id INTEGER, title TEXT)');
        $pdo->exec("INSERT INTO writers (name) VALUES ('Ada'), ('Linus')");
        $pdo->exec("INSERT INTO books (writer_id, title) VALUES (1, 'x'), (1, 'y'), (2, 'z')");
        Model::resetSlot();
        Model::setConnection(new PdoConnectionAdapter($pdo));

        $writers = ShelfWriter::query()->orderBy('id')->with('books')->get();

        self::assertTrue($writers[0]->relationLoaded('books'));
        self::assertCount(2, $writers[0]->getRelation('books'));
        self::assertInstanceOf(ShelvedBook::class, $writers[1]->getRelation('books')[0]);

        $models = [new ShelfWriter(), new ShelfWriter()];
        self::assertSame($models, ShelfWriter::query()->eagerLoadRelations($models), 'no relation requested: untouched');
    }

    /**
     * @return list<string>
     */
    private function names(ModelQuery $query): array
    {
        return array_values($query->orderBy('id')->pluck('name'));
    }
}
