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

use LogicException;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Collection;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Persistence\Fixture\ShelfWriter;
use Middag\Framework\Tests\Tooling\ProvesMethod;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Parity with `Illuminate\Support\Collection` and `Eloquent\Collection`, one
 * method at a time (FW-013): the expected values are what Laravel returns for
 * the same input.
 *
 * @internal
 */
#[CoversClass(Collection::class)]
final class CollectionContractTest extends TestCase
{
    #[Test]
    #[ProvesMethod(Collection::class, 'map')]
    public function mapKeepsKeysAndPassesItemThenKey(): void
    {
        $seen = [];
        $mapped = (new Collection(['a' => 1, 'b' => 2, 5 => 3]))->map(static function (int $item, int|string $key) use (&$seen): int {
            $seen[] = [$item, $key];

            return $item * 10;
        });

        self::assertSame(['a' => 10, 'b' => 20, 5 => 30], $mapped->all());
        self::assertSame([[1, 'a'], [2, 'b'], [3, 5]], $seen);
    }

    #[Test]
    #[ProvesMethod(Collection::class, 'filter')]
    public function filterKeepsKeysPassesItemThenKeyAndDropsFalsyWithoutACallback(): void
    {
        $collection = new Collection([1, 0, 2, null, 3, '', '0', [], 'x']);

        self::assertSame([0 => 1, 2 => 2, 4 => 3, 8 => 'x'], $collection->filter()->all());

        $keys = [];
        $kept = (new Collection(['a' => 1, 'b' => 2, 'c' => 3]))->filter(static function (int $item, string $key) use (&$keys): bool {
            $keys[] = $key;

            return $item > 1;
        });

        self::assertSame(['b' => 2, 'c' => 3], $kept->all());
        self::assertSame(['a', 'b', 'c'], $keys);
    }

    #[Test]
    #[ProvesMethod(Collection::class, 'values')]
    public function valuesReindexes(): void
    {
        self::assertSame([1, 3], (new Collection([0 => 1, 1 => 0, 2 => 3]))->filter()->values()->all());
    }

    #[Test]
    #[ProvesMethod(Collection::class, 'each')]
    public function eachStopsOnFalseOnlyAndReturnsTheSameCollection(): void
    {
        $collection = new Collection(['x' => 1, 'y' => 2, 'z' => 3]);
        $seen = [];

        $returned = $collection->each(static function (int $item, string $key) use (&$seen): ?bool {
            $seen[] = [$item, $key];

            return $item === 2 ? false : null;
        });

        self::assertSame($collection, $returned);
        self::assertSame([[1, 'x'], [2, 'y']], $seen);

        // A falsy value that is not `false` does not stop it (Laravel compares with ===).
        $count = 0;
        $collection->each(static function () use (&$count): int {
            ++$count;

            return 0;
        });
        self::assertSame(3, $count);
    }

    #[Test]
    #[ProvesMethod(Collection::class, 'reduce')]
    public function reduceTakesAnInitialValueAndPassesCarryItemKey(): void
    {
        $collection = new Collection(['a' => 1, 'b' => 2]);

        self::assertSame(13, $collection->reduce(static fn (int $carry, int $item): int => $carry + $item, 10));
        self::assertSame('a1b2', $collection->reduce(static fn (string $carry, int $item, string $key): string => $carry . $key . $item, ''));
        self::assertNull((new Collection())->reduce(static fn (): int => 1));
        self::assertSame(7, (new Collection())->reduce(static fn (): int => 1, 7));
    }

    #[Test]
    #[ProvesMethod(Collection::class, 'first')]
    #[ProvesMethod(Collection::class, 'last')]
    public function firstAndLastReturnTheDefaultWhenNothingMatches(): void
    {
        $collection = new Collection(['a' => 1, 'b' => 2, 'c' => 3]);

        self::assertSame(1, $collection->first());
        self::assertSame(3, $collection->last());
        self::assertSame(2, $collection->first(static fn (int $item): bool => $item > 1));
        self::assertSame(2, $collection->last(static fn (int $item): bool => $item < 3));
        self::assertSame(2, $collection->first(static fn (int $item, string $key): bool => $key === 'b'));

        self::assertNull((new Collection())->first());
        self::assertSame('d', (new Collection())->first(null, 'd'));
        self::assertSame('d', $collection->first(static fn (): bool => false, 'd'));
        self::assertSame('d', $collection->last(static fn (): bool => false, 'd'));
        self::assertSame('lazy', $collection->first(static fn (): bool => false, static fn (): string => 'lazy'), 'a Closure default is called');
        self::assertSame('d', (new Collection())->last(null, 'd'));
    }

    #[Test]
    #[ProvesMethod(Collection::class, 'contains')]
    public function containsTakesACallableAValueAKeyAndValueOrKeyOperatorValue(): void
    {
        $rows = new Collection([['id' => 1, 'name' => 'Ada'], ['id' => 2, 'name' => 'Linus']]);

        // callable: ($item, $key)
        self::assertTrue($rows->contains(static fn (array $row, int $key): bool => $key === 1 && $row['name'] === 'Linus'));
        self::assertFalse($rows->contains(static fn (): bool => false));

        // key and value: loose comparison on the key path
        self::assertTrue($rows->contains('id', 2));
        self::assertTrue($rows->contains('id', '2'));
        self::assertFalse($rows->contains('id', 3));

        // key, operator, value
        self::assertTrue($rows->contains('id', '>', 1));
        self::assertFalse($rows->contains('id', '>', 2));
        self::assertTrue($rows->contains('id', '>=', 2));
        self::assertTrue($rows->contains('id', '<', 2));
        self::assertTrue($rows->contains('id', '!=', 1));
        self::assertTrue($rows->contains('name', '===', 'Ada'));
        self::assertFalse($rows->contains('id', '===', '1'));
        self::assertTrue($rows->contains('id', '!==', '1'));

        // a value: loose in_array
        $values = new Collection([1, 'two', 3.0]);
        self::assertTrue($values->contains('1'));
        self::assertTrue($values->contains(3));
        self::assertFalse($values->contains('three'));

        // a string that names a function is a value, not a callable (Laravel `useAsCallable`)
        self::assertFalse((new Collection(['a']))->contains('strlen'));
        self::assertTrue((new Collection(['strlen']))->contains('strlen'));
    }

    #[Test]
    public function containsAModelComparesClassAndKey(): void
    {
        $one = $this->model(1);
        $collection = new Collection([$one, $this->model(2)]);

        self::assertTrue($collection->contains($this->model(2)));
        self::assertFalse($collection->contains($this->model(3)));
    }

    #[Test]
    public function containsRejectsAnUnknownOperator(): void
    {
        $this->expectException(LogicException::class);
        (new Collection([['a' => 1]]))->contains('a', '~~', 1);
    }

    #[Test]
    #[ProvesMethod(Collection::class, 'pluck')]
    public function pluckReturnsACollectionReadsDottedPathsAndKeysByTheSecondArgument(): void
    {
        $rows = new Collection([
            ['id' => 10, 'user' => ['name' => 'Ada', 'team' => ['code' => 'A']]],
            ['id' => 20, 'user' => ['name' => 'Linus', 'team' => ['code' => 'B']]],
            ['id' => 30, 'user' => ['name' => 'Grace']],
        ]);

        $names = $rows->pluck('user.name');
        self::assertInstanceOf(Collection::class, $names);
        self::assertSame(['Ada', 'Linus', 'Grace'], $names->all());

        self::assertSame(['A', 'B', null], $rows->pluck('user.team.code')->all());
        self::assertSame([10 => 'Ada', 20 => 'Linus', 30 => 'Grace'], $rows->pluck('user.name', 'id')->all());
        self::assertSame(['Ada' => 10, 'Linus' => 20, 'Grace' => 30], $rows->pluck('id', 'user.name')->all());
    }

    #[Test]
    public function pluckReadsModelAttributes(): void
    {
        $collection = new Collection([$this->model(1, 'Ada'), $this->model(2, 'Linus')]);

        self::assertSame(['Ada', 'Linus'], $collection->pluck('name')->all());
        self::assertSame([1 => 'Ada', 2 => 'Linus'], $collection->pluck('name', 'id')->all());
    }

    #[Test]
    #[ProvesMethod(Collection::class, 'keyBy')]
    #[ProvesMethod(Collection::class, 'groupBy')]
    public function keyByAndGroupByTakeAPathOrACallable(): void
    {
        $rows = new Collection([
            ['id' => 1, 'role' => 'admin'],
            ['id' => 2, 'role' => 'user'],
            ['id' => 3, 'role' => 'admin'],
        ]);

        self::assertSame([1, 2, 3], array_keys($rows->keyBy('id')->all()));
        self::assertSame(['a1', 'a2', 'a3'], array_keys($rows->keyBy(static fn (array $row): string => 'a' . $row['id'])->all()));

        $groups = $rows->groupBy('role');
        self::assertSame(['admin', 'user'], array_keys($groups->all()));
        self::assertInstanceOf(Collection::class, $groups['admin']);
        self::assertSame([1, 3], $groups['admin']->pluck('id')->all());

        $kept = $rows->groupBy('role', true);
        self::assertSame([0, 2], array_keys($kept['admin']->all()));

        $byParity = $rows->groupBy(static fn (array $row): bool => $row['id'] % 2 === 0);
        self::assertSame([0, 1], array_keys($byParity->all()), 'a boolean group key becomes 0 or 1');
    }

    #[Test]
    #[ProvesMethod(Collection::class, 'find')]
    public function findTakesAKeyAModelOrAnArrayOfKeys(): void
    {
        $a = $this->model(1, 'Ada');
        $b = $this->model(2, 'Linus');
        $c = $this->model(3, 'Grace');
        $collection = new Collection([$a, $b, $c]);

        self::assertSame($b, $collection->find(2));
        self::assertSame($b, $collection->find('2'), 'loose comparison, as Laravel');
        self::assertSame($c, $collection->find($c));
        self::assertNull($collection->find(99));
        self::assertSame('none', $collection->find(99, 'none'));

        $several = $collection->find([1, 3]);
        self::assertInstanceOf(Collection::class, $several);
        self::assertSame([0 => $a, 2 => $c], $several->all(), 'keys are kept');

        $none = $collection->find([]);
        self::assertInstanceOf(Collection::class, $none);
        self::assertTrue($none->isEmpty());
    }

    #[Test]
    #[ProvesMethod(Collection::class, 'modelKeys')]
    public function modelKeysListsThePrimaryKeys(): void
    {
        self::assertSame([1, 2], (new Collection([$this->model(1), $this->model(2)]))->modelKeys());
    }

    #[Test]
    #[ProvesMethod(Collection::class, 'toArray')]
    public function toArrayCallsToArrayOnModelsAndNestedCollectionsAndKeepsKeys(): void
    {
        $collection = new Collection([
            'x' => $this->model(1, 'Ada'),
            'y' => new Collection([$this->model(2, 'Linus')]),
            'z' => 'plain',
        ]);

        self::assertSame([
            'x' => ['id' => 1, 'name' => 'Ada'],
            'y' => [['id' => 2, 'name' => 'Linus']],
            'z' => 'plain',
        ], $collection->toArray());
    }

    #[Test]
    #[ProvesMethod(Collection::class, 'jsonSerialize')]
    public function jsonEncodingKeepsKeysAsLaravelDoes(): void
    {
        $collection = new Collection([$this->model(1, 'Ada'), $this->model(2, 'Linus')]);

        self::assertSame('[{"id":1,"name":"Ada"},{"id":2,"name":"Linus"}]', json_encode($collection));
        // filter() keeps keys, so a gap makes it an object, exactly as in Laravel.
        self::assertSame('{"1":{"id":2,"name":"Linus"}}', json_encode($collection->filter(static fn (Model $m): bool => $m->getKey() === 2)));
        self::assertSame('[{"id":2,"name":"Linus"}]', json_encode($collection->filter(static fn (Model $m): bool => $m->getKey() === 2)->values()));
    }

    #[Test]
    #[ProvesMethod(Collection::class, 'count')]
    #[ProvesMethod(Collection::class, 'isEmpty')]
    #[ProvesMethod(Collection::class, 'isNotEmpty')]
    public function countAndEmptinessChecks(): void
    {
        self::assertSame(2, (new Collection([1, 2]))->count());
        self::assertTrue((new Collection())->isEmpty());
        self::assertFalse((new Collection())->isNotEmpty());
        self::assertTrue((new Collection([null]))->isNotEmpty());
    }

    #[Test]
    #[ProvesMethod(Collection::class, '__construct')]
    #[ProvesMethod(Collection::class, 'all')]
    public function constructKeepsTheItemsAndKeysAndAllReturnsThem(): void
    {
        self::assertSame(['a' => 1, 5 => 2], (new Collection(['a' => 1, 5 => 2]))->all());
        self::assertSame([], (new Collection())->all());
    }

    #[Test]
    #[ProvesMethod(Collection::class, 'getIterator')]
    public function iteratingYieldsKeyAndValue(): void
    {
        $seen = [];
        foreach (new Collection(['x' => 1, 'y' => 2]) as $key => $value) {
            $seen[$key] = $value;
        }

        self::assertSame(['x' => 1, 'y' => 2], $seen);
    }

    #[Test]
    #[ProvesMethod(Collection::class, 'offsetExists')]
    #[ProvesMethod(Collection::class, 'offsetGet')]
    #[ProvesMethod(Collection::class, 'offsetSet')]
    #[ProvesMethod(Collection::class, 'offsetUnset')]
    public function arrayAccessReadsAndNeverWrites(): void
    {
        $collection = new Collection(['a' => 1, 'n' => null]);

        self::assertSame(1, $collection['a']);
        self::assertTrue(isset($collection['a']));
        self::assertFalse(isset($collection['n']), 'isset() is false for null, as Laravel');
        self::assertFalse(isset($collection['missing']));

        try {
            $collection['b'] = 2;
            self::fail('offsetSet must throw');
        } catch (LogicException) {
            self::assertSame(['a' => 1, 'n' => null], $collection->all());
        }

        $this->expectException(LogicException::class);
        unset($collection['a']);
    }

    #[Test]
    #[ProvesMethod(Collection::class, 'load')]
    public function loadEagerLoadsOntoTheModelsAndReturnsTheSameCollection(): void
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

        try {
            $writers = ShelfWriter::query()->orderBy('id')->get();

            self::assertSame($writers, $writers->load('books'));
            self::assertCount(2, $writers[0]->getRelation('books'));
            self::assertCount(1, $writers[1]->getRelation('books'));
            self::assertSame($writers, $writers->load(), 'no relation: untouched');
            $empty = new Collection();
            self::assertSame($empty, $empty->load('books'), 'an empty collection loads nothing');
        } finally {
            Model::resetSlot();
        }
    }

    private function model(int $id, string $name = 'n'): Model
    {
        $model = new class extends Model {
            protected string $table = 'people';

            /** @var list<string> */
            protected array $fillable = ['id', 'name'];
        };
        $model->fill(['id' => $id, 'name' => $name]);

        return $model;
    }
}
