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

use Middag\Framework\Exception\MiddagNotFoundException;
use Middag\Framework\Persistence\Collection;
use Middag\Framework\Persistence\Internal\ReadFilter;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Tests\Persistence\Fixture\ActiveScope;
use Middag\Framework\Tests\Persistence\Fixture\Gadget;
use Middag\Framework\Tests\Persistence\Fixture\GadgetDatabase;
use Middag\Framework\Tests\Persistence\Fixture\ScopedGadget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FW-013: a model that was read across the scope (an administrator reading
 * another tenant's row) saves and deletes with one affected row. One that was
 * read under it is never written to a row that the scope hides, unless the row
 * left the scope by a change of its own. fresh() and refresh() read under the
 * scope, as a list does.
 *
 * @internal
 */
#[CoversClass(Model::class)]
#[CoversClass(ReadFilter::class)]
final class GlobalScopeInstanceTest extends TestCase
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
    public function saveUpdatesTheRowOfAnotherTenant(): void
    {
        $row = $this->otherTenantRow();
        $row->name = 'c2';

        self::assertTrue($row->save());
        self::assertNotNull(ScopedGadget::query()->withoutGlobalScopes()->where('name', 'c2')->first(), 'the UPDATE matched its row');
    }

    #[Test]
    public function deleteRemovesTheRowOfAnotherTenant(): void
    {
        $row = $this->otherTenantRow();

        self::assertTrue($row->delete());
        self::assertSame(3, ScopedGadget::query()->withoutGlobalScopes()->count());
        self::assertNull(ScopedGadget::query()->withoutGlobalScopes()->find($row->getKey()));
    }

    #[Test]
    public function freshAndRefreshReadUnderTheScope(): void
    {
        $row = ScopedGadget::query()->where('name', 'a')->first();
        self::assertInstanceOf(ScopedGadget::class, $row);
        $row->newModelQuery()->where('name', 'a')->update(['name' => 'seen']);

        self::assertSame('seen', $row->fresh()?->name);
        self::assertSame('seen', $row->refresh()->name);
    }

    #[Test]
    public function aRowThatTheScopeHidesIsNotReadAgain(): void
    {
        $row = $this->otherTenantRow();
        $row->newModelQuery()->where('name', 'c')->update(['name' => 'seen']);

        self::assertNull($row->fresh());
        self::assertSame('seen', ScopedGadget::query()->withoutGlobalScopes()->find($row->getKey())?->name, 'The way to read it with no filter.');

        try {
            $row->refresh();
            self::fail('refresh() kept the old values in silence.');
        } catch (MiddagNotFoundException $notFound) {
            self::assertSame(ScopedGadget::class . ' not found for the given key.', $notFound->getMessage());
            self::assertSame('c', $row->name);
        }
    }

    #[Test]
    public function refreshTakesTheFilterOfTheNewRead(): void
    {
        $tenant = 1;
        $this->scopeBy($tenant);
        $row = Gadget::query()->withoutGlobalScopes()->where('name', 'a')->first();
        self::assertInstanceOf(Gadget::class, $row);
        $row->refresh();
        $tenant = 2;
        $row->name = 'taken';

        $this->expectException(MiddagNotFoundException::class);
        $row->save();
    }

    #[Test]
    public function aMassQueryStillHonoursTheScopeWhileTheInstanceDoesNot(): void
    {
        $row = $this->otherTenantRow();

        self::assertSame(0, ScopedGadget::query()->where('id', $row->getKey())->update(['name' => 'nope']));
        self::assertSame(1, $row->newModelQuery()->where('id', $row->getKey())->update(['name' => 'yes']));
    }

    #[Test]
    public function aWriteOfARowThatTheFilterNowHidesIsNotFound(): void
    {
        foreach (['save', 'delete'] as $write) {
            $tenant = 1;
            $row = $this->readUnder($tenant, 'a');
            $row->name = 'taken';
            $tenant = 2;

            try {
                $row->{$write}();
                self::fail($write . '() reached a row that the filter hides.');
            } catch (MiddagNotFoundException $notFound) {
                self::assertSame(Gadget::class . ' not found for the given key.', $notFound->getMessage());
            }

            self::assertSame(['a', 'b', 'c', 'd'], $this->names());

            // Back under the filter that it was read with, the same record is written.
            $tenant = 1;
            self::assertTrue($row->{$write}());
            self::assertNotSame(['a', 'b', 'c', 'd'], $this->names());
            Model::setConnection(GadgetDatabase::create());
        }
    }

    #[Test]
    public function anIdThatWasNotReadIsLookedForUnderTheFilter(): void
    {
        $tenant = 1;

        foreach (['save', 'delete'] as $write) {
            $row = $this->readUnder($tenant, 'a');
            $row->setAttribute('id', 3);
            $row->name = 'taken';

            try {
                $row->{$write}();
                self::fail($write . '() reached the row of another customer.');
            } catch (MiddagNotFoundException) {
                self::assertSame(['a', 'b', 'c', 'd'], $this->names());
            }
        }

        $row = $this->readUnder($tenant, 'a');
        $row->setAttribute('id', 2);
        $row->name = 'b2';
        self::assertTrue($row->save());
        self::assertSame(['a', 'b2', 'c', 'd'], $this->names(), 'A row of the same customer is written as before.');
    }

    #[Test]
    public function aRowThatItsOwnChangeTookOutOfAScopeIsStillWritten(): void
    {
        Gadget::addGlobalScope(new ActiveScope());
        $row = Gadget::query()->where('name', 'a')->first();
        self::assertInstanceOf(Gadget::class, $row);

        $row->active = 0;
        self::assertTrue($row->save());
        self::assertNull(Gadget::find($row->getKey()));

        $row->name = 'a2';
        self::assertTrue($row->save());
        $row->active = 1;
        self::assertTrue($row->save());
        self::assertSame('a2', Gadget::find($row->getKey())?->name);

        $row->active = 0;
        $row->save();
        self::assertTrue($row->delete());
    }

    #[Test]
    public function aRowThatSomebodyElseTookOutOfAScopeIsStillWritten(): void
    {
        Gadget::addGlobalScope(new ActiveScope());
        $row = Gadget::query()->where('name', 'a')->first();
        self::assertInstanceOf(Gadget::class, $row);
        $row->newModelQuery()->where('id', $row->getKey())->update(['active' => 0]);

        $row->name = 'a2';
        self::assertTrue($row->save());
        self::assertSame(['a2', 'b', 'c', 'd'], $this->names());
    }

    #[Test]
    public function aScopeWithAValueThatChangesByItselfDoesNotStopTheOwnChange(): void
    {
        // As `published_at <= now()`: each application gives another value.
        $clock = 1;
        Gadget::addGlobalScope('until', static function (ModelQuery $query) use (&$clock): void {
            $query->where('active', '<=', $clock++);
        });
        $row = Gadget::query()->where('name', 'a')->first();
        self::assertInstanceOf(Gadget::class, $row);

        $row->active = 1000;
        self::assertTrue($row->save());
        $row->name = 'a2';
        self::assertTrue($row->save());
        self::assertSame(['a2', 'b', 'c', 'd'], $this->names());
    }

    #[Test]
    public function leavingAnotherScopeDoesNotOpenTheRowToAnotherCustomer(): void
    {
        Gadget::addGlobalScope(new ActiveScope());
        $tenant = 1;
        $row = $this->readUnder($tenant, 'a');
        $row->active = 0;
        $row->save();

        $tenant = 2;
        $row->name = 'taken';

        $this->expectException(MiddagNotFoundException::class);
        $row->save();
    }

    #[Test]
    public function everyWayToReadRemembersTheFilter(): void
    {
        $tenant = 1;
        $this->scopeBy($tenant);
        $query = Gadget::query()->where('name', 'b')->orWhere('name', 'a')->orderBy('name');
        $chunked = [];
        $query->chunk(5, static function (Collection $rows) use (&$chunked): void {
            $chunked = $rows->all();
        });
        $rows = [
            'get' => $query->get()->first(),
            'first' => $query->first(),
            'find' => Gadget::find(1),
            'paginate' => $query->paginate(1, 5)->items()[0],
            'cursor' => iterator_to_array($query->cursor(), false)[0],
            'lazy' => iterator_to_array($query->lazy(), false)[0],
            'chunk' => $chunked[0],
        ];
        $tenant = 2;

        foreach ($rows as $how => $row) {
            self::assertInstanceOf(Gadget::class, $row, $how);
            $row->name = 'taken';

            try {
                $row->save();
                self::fail($how . ' forgot the filter.');
            } catch (MiddagNotFoundException) {
                self::assertSame(['a', 'b', 'c', 'd'], $this->names(), $how);
            }
        }
    }

    #[Test]
    public function aRecordReadWithNoScopeIsWrittenWithNoneWhateverTheCustomer(): void
    {
        $tenant = 1;
        $this->scopeBy($tenant);
        $row = Gadget::query()->withoutGlobalScopes()->where('name', 'c')->first();
        self::assertInstanceOf(Gadget::class, $row);
        $tenant = 3;

        $row->name = 'c2';
        self::assertTrue($row->save());
        self::assertTrue($row->delete());
        self::assertSame(['a', 'b', 'd'], $this->names());
    }

    #[Test]
    public function aRecordReadUnderAScopeCanBeSerialized(): void
    {
        $tenant = 1;
        $row = unserialize(serialize($this->readUnder($tenant, 'a')));

        self::assertInstanceOf(Gadget::class, $row);
        $row->name = 'a2';
        self::assertTrue($row->save());
        self::assertSame(['a2', 'b', 'c', 'd'], $this->names());
    }

    private function readUnder(int &$tenant, string $name): Gadget
    {
        $this->scopeBy($tenant);
        $row = Gadget::query()->where('name', $name)->first();
        self::assertInstanceOf(Gadget::class, $row);

        return $row;
    }

    /**
     * A filter that follows the customer of the moment, as the one of a request or of a worker does.
     */
    private function scopeBy(int &$tenant): void
    {
        Gadget::addGlobalScope('tenant', static function (ModelQuery $query) use (&$tenant): void {
            $query->where('tenant', $tenant);
        });
    }

    /**
     * @return list<string>
     */
    private function names(): array
    {
        return array_values(array_map(strval(...), (new Gadget())->newModelQuery()->orderBy('id')->pluck('name')));
    }

    private function otherTenantRow(): ScopedGadget
    {
        $row = ScopedGadget::query()->withoutGlobalScopes()->where('name', 'c')->first();
        self::assertInstanceOf(ScopedGadget::class, $row);

        return $row;
    }
}
