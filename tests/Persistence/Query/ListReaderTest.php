<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence\Query;

use InvalidArgumentException;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Persistence\Query\ListReader;
use Middag\Framework\Persistence\Query\Page;
use Middag\Framework\Persistence\Query\QueryBuilder;
use Middag\Framework\Tests\Persistence\Fixture\Writer;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A list asked from outside: a largest size that the server sets, and an order
 * that does not tie. A query made inside the program keeps having no limit.
 *
 * @internal
 */
final class ListReaderTest extends TestCase
{
    private PdoConnectionAdapter $connection;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE writers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $pdo->exec('CREATE TABLE books (id INTEGER PRIMARY KEY AUTOINCREMENT, writer_id INTEGER, title TEXT)');
        $pdo->exec("INSERT INTO writers (name) VALUES ('Plan 1'), ('Plan 2'), ('Plan 3'), ('Plan 4'), ('Plan 5')");

        $this->connection = new PdoConnectionAdapter($pdo);
        Model::setConnection($this->connection);
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function whoAsksForMoreThanTheMaximumReceivesTheMaximum(): void
    {
        $page = $this->reader()->read($this->writers()->orderBy('name'), 1, 1000);

        self::assertSame([1, 2, 3, 4], $this->ids($page));
        self::assertSame(4, $page->perpage());
        self::assertSame(5, $page->total());
        self::assertTrue($this->hasMore($page));
    }

    #[Test]
    public function nobodySaysASizeAndTheLastPageSaysThatThereIsNoMore(): void
    {
        $first = $this->reader()->read($this->writers(), null, null);
        $next = $this->reader()->read($this->writers(), 2, null);

        self::assertSame([1, 2, 3], $this->ids($first));
        self::assertTrue($this->hasMore($first));
        self::assertSame([4, 5], $this->ids($next));
        self::assertFalse($this->hasMore($next));
    }

    #[Test]
    public function rowsWithTheSameValueNeitherRepeatNorGetLost(): void
    {
        $this->writers()->where('id', '>', 0)->update(['name' => 'Same']);
        $query = $this->writers()->orderBy('name');

        $seen = [];

        foreach (range(1, 5) as $number) {
            $seen = [...$seen, ...$this->ids($this->reader()->read($query, $number, 1))];
        }

        self::assertSame([1, 2, 3, 4, 5], $seen);
    }

    #[Test]
    public function aSearchHasALargestSizeTooAndSaysHowManyThereAre(): void
    {
        $page = $this->reader()->read($this->writers()->where('name', 'like', 'Plan%'), 1, 1000);
        $one = $this->reader()->read($this->writers()->where('name', 'like', 'Plan 5%'), 1, null);

        self::assertCount(4, $page);
        self::assertSame(5, $page->total());
        self::assertTrue($this->hasMore($page));
        self::assertSame([5], $this->ids($one));
        self::assertFalse($this->hasMore($one));
    }

    #[Test]
    #[DataProvider('numbersThatAreNoNumber')]
    public function aMissingZeroOrNegativeNumberIsTheDefault(?int $number): void
    {
        $page = $this->reader()->read($this->writers(), $number, $number);

        self::assertSame(1, $page->page());
        self::assertSame(3, $page->perpage());
        self::assertSame([1, 2, 3], $this->ids($page));
    }

    /**
     * @return iterable<string, array{null|int}>
     */
    public static function numbersThatAreNoNumber(): iterable
    {
        yield 'missing' => [null];

        yield 'zero' => [0];

        yield 'negative' => [-7];
    }

    #[Test]
    public function aPageFarPastTheEndIsEmptyAndNotAnError(): void
    {
        $page = $this->reader()->read($this->writers(), PHP_INT_MAX, 4);

        self::assertTrue($page->isEmpty());
        self::assertFalse($this->hasMore($page));
    }

    #[Test]
    public function theDefaultsAreTwentyAndAHundred(): void
    {
        $reader = new ListReader();

        self::assertSame(20, $reader->read($this->writers(), null, null)->perpage());
        self::assertSame(100, $reader->read($this->writers(), null, 101)->perpage());
        self::assertSame(100, $reader->read($this->writers(), null, 100)->perpage());
    }

    #[Test]
    #[DataProvider('sizesThatCannotBe')]
    public function sizesThatCannotBeAreRefused(int $default, int $max): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ListReader($default, $max);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function sizesThatCannotBe(): iterable
    {
        yield 'no default' => [0, 100];

        yield 'a default above the maximum' => [20, 10];
    }

    #[Test]
    public function theLastColumnIsAddedOnlyWhenTheOrderDoesNotHaveIt(): void
    {
        foreach (['id', 'writers.id'] as $column) {
            $page = $this->reader()->read($this->writers()->orderBy('name')->orderBy($column, 'desc'), 1, 2);
            self::assertSame([1, 2], $this->ids($page));

            $descending = $this->reader()->read($this->writers()->orderBy($column, 'desc'), 1, 2);
            self::assertSame([5, 4], $this->ids($descending));
        }

        self::assertTrue($this->writers()->orderBy('id')->hasOrderOn('writers.id'));
        self::assertTrue($this->writers()->orderBy('writers.id')->hasOrderOn('id'));
        self::assertFalse($this->writers()->orderBy('books.id')->hasOrderOn('id'));
        self::assertFalse($this->writers()->orderBy('name')->hasOrderOn('id'));
    }

    #[Test]
    public function anotherColumnCanBeTheLastOne(): void
    {
        $this->connection->execute("INSERT INTO books (writer_id, title) VALUES (2, 'B'), (1, 'A')");

        $query = $this->writers()->select('writers.id')->join('books', 'books.writer_id', '=', 'writers.id');

        self::assertSame([1, 2], $this->ids($this->reader()->read($query, null, null, 'writers.id')));
        self::assertSame([2, 1], $this->ids($this->reader()->read($query, null, null, 'books.id')));
    }

    #[Test]
    public function aQueryOfAModelGivesModelsUnderItsScopes(): void
    {
        $query = Writer::query()->withGlobalScope('not the first', static function (ModelQuery $scoped): void {
            $scoped->where('id', '>', 1)->orderBy('name', 'desc');
        });

        $page = $this->reader()->read($query, 1, 2);

        self::assertContainsOnlyInstancesOf(Writer::class, $page->items());
        self::assertSame(['Plan 5', 'Plan 4'], array_map(static fn (Writer $writer): mixed => $writer->name, $page->items()));
        self::assertSame(4, $page->total());
        self::assertSame(2, $page->perpage());
    }

    #[Test]
    public function theQueryReceivedDoesNotChange(): void
    {
        $builder = $this->writers()->orderBy('name');
        $model = Writer::query()->orderBy('name');
        $before = [$builder->toSql(), $model->toSql()];

        $this->reader()->read($builder, 1, 2);
        $this->reader()->read($model, 1, 2);

        self::assertSame($before, [$builder->toSql(), $model->toSql()]);
    }

    #[Test]
    public function aQueryMadeInsideTheProgramHasNoLimit(): void
    {
        $this->connection->execute("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 145) INSERT INTO writers (name) SELECT 'More' FROM n");

        self::assertCount(150, $this->writers()->get());
        self::assertCount(150, $this->writers()->paginate(1, 1000));
        self::assertCount(150, Writer::query()->get());
        self::assertCount(150, Writer::query()->paginate(1, 1000));
    }

    #[Test]
    public function theContainerBindsItAndTheApplicationMayBindItsOwnNumbers(): void
    {
        $container = new ContainerBuilder();
        FrameworkDefaults::register($container);
        $default = $container->get(ListReader::class);

        $own = new ContainerBuilder();
        $own->register(ListReader::class, ListReader::class)->setArguments([3, 4]);
        FrameworkDefaults::register($own);
        $bound = $own->get(ListReader::class);

        self::assertInstanceOf(ListReader::class, $default);
        self::assertSame(100, $default->read($this->writers(), null, 1000)->perpage());
        self::assertInstanceOf(ListReader::class, $bound);
        self::assertSame(4, $bound->read($this->writers(), null, 1000)->perpage());
    }

    private function reader(): ListReader
    {
        return new ListReader(3, 4);
    }

    private function writers(): QueryBuilder
    {
        return QueryBuilder::on($this->connection, 'writers');
    }

    /**
     * @param Page<array<string, mixed>> $page
     *
     * @return list<int>
     */
    private function ids(Page $page): array
    {
        return array_map(static fn (array $row): int => (int) $row['id'], array_values($page->items()));
    }

    /**
     * @param Page<mixed> $page
     */
    private function hasMore(Page $page): bool
    {
        return $page->page() < $page->pages();
    }
}
