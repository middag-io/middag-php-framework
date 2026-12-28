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

use Closure;
use LogicException;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Persistence\Query\QueryBuilder;
use Middag\Framework\Tests\Persistence\Fixture\Gadget;
use Middag\Framework\Tests\Persistence\Fixture\GadgetDatabase;
use Middag\Framework\Tests\Persistence\Fixture\ScopedGadget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FW-013: update() and delete() with no condition of the caller are refused,
 * and updateAll() and deleteAll() reach every row of the query.
 *
 * @internal
 */
final class WholeTableWriteTest extends TestCase
{
    private PdoConnectionAdapter $connection;

    protected function setUp(): void
    {
        $this->connection = GadgetDatabase::create();
        Model::setConnection($this->connection);
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    /**
     * @param callable(PdoConnectionAdapter): mixed $write
     */
    #[Test]
    #[DataProvider('writesWithNoConditionOfTheCaller')]
    public function aWriteWithNoConditionOfTheCallerIsRefused(callable $write, string $wayOut): void
    {
        $before = $this->rows();

        try {
            $write($this->connection);
            self::fail('The write ran on the whole table.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('where()', $logicException->getMessage());
            self::assertStringContainsString($wayOut, $logicException->getMessage());
        }

        self::assertSame($before, $this->rows());
    }

    /**
     * @return iterable<string, array{callable(PdoConnectionAdapter): mixed, string}>
     */
    public static function writesWithNoConditionOfTheCaller(): iterable
    {
        yield 'builder update' => [static fn (PdoConnectionAdapter $c): int => QueryBuilder::on($c, 'gadgets')->update(['active' => 0]), 'updateAll()'];

        yield 'builder delete' => [static fn (PdoConnectionAdapter $c): int => QueryBuilder::on($c, 'gadgets')->delete(), 'deleteAll()'];

        yield 'a group that added nothing' => [static fn (PdoConnectionAdapter $c): int => QueryBuilder::on($c, 'gadgets')->where(static function (QueryBuilder $group): void {
            $group->where(static function (): void {});
        })->delete(), 'deleteAll()'];

        yield 'an order and a limit' => [static fn (PdoConnectionAdapter $c): int => QueryBuilder::on($c, 'gadgets')->orderBy('id')->limit(1)->update(['active' => 0]), 'updateAll()'];

        yield 'model update' => [static fn (): int => Gadget::query()->update(['active' => 0]), 'updateAll()'];

        yield 'model delete' => [static fn (): int => Gadget::query()->delete(), 'deleteAll()'];

        yield 'only the condition of a scope, update' => [static fn (): int => ScopedGadget::query()->update(['active' => 0]), 'updateAll()'];

        yield 'only the condition of a scope, delete' => [static fn (): int => ScopedGadget::query()->delete(), 'deleteAll()'];

        yield 'only the condition of a scope, through the builder' => [static fn (): int => ScopedGadget::query()->toBuilder()->clone()->delete(), 'deleteAll()'];
    }

    /**
     * @param Closure(PdoConnectionAdapter): int $write
     */
    #[Test]
    #[DataProvider('writesWithALimit')]
    public function aWriteWithALimitIsRefusedWhereTheEngineHasNone(Closure $write): void
    {
        $before = QueryBuilder::on($this->connection, 'gadgets')->count();

        try {
            $write($this->connection);
            self::fail('Every matching row would have been written.');
        } catch (LogicException $refused) {
            self::assertStringContainsString('limit()', $refused->getMessage());
        }

        self::assertSame($before, QueryBuilder::on($this->connection, 'gadgets')->count());
    }

    /**
     * @return iterable<string, array{Closure(PdoConnectionAdapter): int}>
     */
    public static function writesWithALimit(): iterable
    {
        yield 'an update' => [static fn (PdoConnectionAdapter $c): int => QueryBuilder::on($c, 'gadgets')->where('id', '>', 0)->limit(1)->update(['active' => 0])];

        yield 'an update of every row' => [static fn (PdoConnectionAdapter $c): int => QueryBuilder::on($c, 'gadgets')->limit(1)->updateAll(['active' => 0])];

        yield 'builder' => [static fn (PdoConnectionAdapter $c): int => QueryBuilder::on($c, 'gadgets')->where('id', '>', 0)->limit(1)->delete()];

        yield 'every row' => [static fn (PdoConnectionAdapter $c): int => QueryBuilder::on($c, 'gadgets')->orderBy('id')->limit(1)->deleteAll()];

        yield 'model' => [static fn (): int => Gadget::query()->where('id', '>', 0)->limit(1)->delete()];
    }

    #[Test]
    public function theTwoCallsReachEveryRowOfTheTable(): void
    {
        self::assertSame(4, QueryBuilder::on($this->connection, 'gadgets')->updateAll(['name' => 'z']));
        self::assertSame(['z', 'z', 'z', 'z'], array_column($this->rows(), 'name'));

        self::assertSame(4, QueryBuilder::on($this->connection, 'gadgets')->deleteAll());
        self::assertSame([], $this->rows());
    }

    #[Test]
    public function aScopeStillAppliesToTheTwoCalls(): void
    {
        self::assertSame(2, ScopedGadget::query()->updateAll(['name' => 'z']));
        self::assertSame(['z', 'z', 'c', 'd'], array_column($this->rows(), 'name'));

        self::assertSame(2, ScopedGadget::query()->deleteAll());
        self::assertSame(['c', 'd'], array_column($this->rows(), 'name'));
    }

    #[Test]
    public function aConditionOfTheCallerIsEnough(): void
    {
        self::assertSame(1, ScopedGadget::active()->update(['name' => 'z']), 'A local scope is a call of the caller.');
        self::assertSame(1, ScopedGadget::query()->toBuilder()->where('name', 'z')->delete(), 'A condition added after the scope counts.');
        self::assertSame(1, Gadget::query()->where(static function (QueryBuilder $group): void {
            $group->where('name', 'b');
        })->delete());
        self::assertSame(['c', 'd'], array_column($this->rows(), 'name'));
    }

    #[Test]
    public function updateOrInsertWithNoAttributeKeepsATableOfOneRow(): void
    {
        $settings = QueryBuilder::on($this->connection, 'gadgets');
        $settings->deleteAll();

        self::assertTrue($settings->updateOrInsert([], ['name' => 'first']));
        self::assertTrue($settings->updateOrInsert([], ['name' => 'second']));
        self::assertSame(['second'], array_column($this->rows(), 'name'));
    }

    #[Test]
    public function aRefusedCallLeavesTheQueryUsable(): void
    {
        $query = ScopedGadget::query();
        self::assertInstanceOf(ModelQuery::class, $query);

        try {
            $query->delete();
            self::fail('The delete ran on every row of the scope.');
        } catch (LogicException) {
            self::assertSame(1, $query->where('name', 'a')->delete());
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return array_values($this->connection->fetchAll('SELECT id, name, active FROM gadgets ORDER BY id'));
    }
}
