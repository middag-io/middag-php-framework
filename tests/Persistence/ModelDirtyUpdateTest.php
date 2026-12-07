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

use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\Query\QueryBuilder;
use Middag\Framework\Tests\Persistence\Fixture\Gadget;
use Middag\Framework\Tests\Persistence\Fixture\GadgetDatabase;
use Middag\Framework\Tests\Persistence\Query\Fixture\ExhaustiveMatchConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FW-013: save() on an existing model writes only the attributes that changed
 * since it was read or saved, as Eloquent does, so a stale copy does not put
 * back the columns another writer changed.
 *
 * @internal
 */
#[CoversClass(Model::class)]
final class ModelDirtyUpdateTest extends TestCase
{
    private PdoConnectionAdapter $adapter;

    protected function setUp(): void
    {
        Model::resetSlot();
        $this->adapter = GadgetDatabase::create();
        Model::setConnection($this->adapter);
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function twoCopiesThatChangeDifferentColumnsKeepBothWrites(): void
    {
        $first = Gadget::findOrFail(1);
        $second = Gadget::findOrFail(1);

        $first->name = 'renamed';
        self::assertTrue($first->save());

        $second->tenant = 9;
        self::assertTrue($second->save());

        $row = Gadget::findOrFail(1);
        self::assertSame('renamed', $row->name);
        self::assertSame(9, (int) $row->tenant);
    }

    #[Test]
    public function aSaveWithNothingDirtyWritesNothing(): void
    {
        $copy = Gadget::findOrFail(1);
        $this->adapter->execute("UPDATE gadgets SET name = 'changed elsewhere' WHERE id = 1");

        self::assertTrue($copy->save());

        self::assertSame('changed elsewhere', Gadget::findOrFail(1)->name);
    }

    #[Test]
    public function aValueThatStoresAsTheOriginalIsNotDirty(): void
    {
        $gadget = Gadget::findOrFail(1);

        $gadget->tenant = (int) $gadget->getOriginal('tenant');
        $gadget->name = $gadget->getOriginal('name');

        self::assertFalse($gadget->isDirty());
        self::assertSame([], $gadget->getDirty());
    }

    #[Test]
    public function dirtyStateFollowsAssignmentAndSave(): void
    {
        $gadget = Gadget::findOrFail(1);
        self::assertFalse($gadget->isDirty());

        $gadget->name = 'x';
        self::assertTrue($gadget->isDirty());
        self::assertTrue($gadget->isDirty('name'));
        self::assertFalse($gadget->isDirty('tenant'));
        self::assertSame(['name' => 'x'], $gadget->getDirty());
        self::assertSame('a', $gadget->getOriginal('name'));

        $gadget->save();

        self::assertFalse($gadget->isDirty());
        self::assertSame('x', $gadget->getOriginal('name'));
    }

    #[Test]
    public function aNewModelIsDirtyUntilInsertedAndCleanAfter(): void
    {
        $gadget = new Gadget(['name' => 'new']);
        self::assertTrue($gadget->isDirty('name'));

        $gadget->save();

        self::assertFalse($gadget->isDirty());
        self::assertSame('new', $gadget->getOriginal('name'));
    }

    #[Test]
    public function refreshMakesTheReadValuesTheOriginal(): void
    {
        $gadget = Gadget::findOrFail(1);
        $gadget->name = 'local';

        $gadget->refresh();

        self::assertFalse($gadget->isDirty());
        self::assertSame('a', $gadget->name);
    }

    #[Test]
    public function anAdapterThatDoesNotKnowUpdateLimitReadsAsUnsupported(): void
    {
        $this->adapter->execute("UPDATE gadgets SET name = 'twin' WHERE id IN (1, 2)");
        $connection = new ExhaustiveMatchConnection($this->adapter);

        self::assertTrue(QueryBuilder::on($connection, 'gadgets')->updateOrInsert(['name' => 'twin'], ['tenant' => 7]));

        self::assertSame(2, (int) $this->adapter->fetch('SELECT COUNT(*) AS n FROM gadgets WHERE tenant = 7')['n'], 'without the claim every matching row is updated');
    }
}
