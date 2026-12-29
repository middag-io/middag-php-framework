<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence\Query;

use InvalidArgumentException;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\Query\ListOrder;
use Middag\Framework\Persistence\Query\ListReader;
use Middag\Framework\Persistence\Query\QueryBuilder;
use Middag\Framework\Tests\Persistence\Fixture\Writer;
use Middag\Ui\Table\CrudBuilder;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ListOrder::class)]
final class ListOrderTest extends TestCase
{
    private PdoConnectionAdapter $connection;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE writers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $pdo->exec("INSERT INTO writers (name) VALUES ('Bia'), ('Ana'), ('Caio')");

        $this->connection = new PdoConnectionAdapter($pdo);
        Model::setConnection($this->connection);
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    /**
     * @param list<string>                             $names
     * @param array{column: string, direction: string} $inUse
     */
    #[Test]
    #[DataProvider('addresses')]
    public function theAddressChoosesOnlyAnOrderThatTheListDeclares(mixed $sort, mixed $direction, array $names, array $inUse): void
    {
        $order = $this->order()->asked($sort, $direction);
        $query = QueryBuilder::on($this->connection, 'writers');

        self::assertSame($names, array_column((new ListReader())->read($order->applyTo($query), 1, 10)->items(), 'name'));
        self::assertSame($names, array_map(static fn (Writer $writer): string => $writer->name, (new ListReader())->read($order->applyTo(Writer::query()), 1, 10)->items()));
        self::assertSame($inUse, $order->toArray());
        self::assertSame('SELECT * FROM "writers"', $query->toSql(), 'the query received does not change');
    }

    /** @return iterable<string, array{mixed, mixed, list<string>, array{column: string, direction: string}}> */
    public static function addresses(): iterable
    {
        $default = [['Caio', 'Ana', 'Bia'], ['column' => 'since', 'direction' => 'desc']];

        yield 'nothing asked' => [null, null, ...$default];

        yield 'a declared one' => ['name', 'desc', ['Caio', 'Bia', 'Ana'], ['column' => 'name', 'direction' => 'desc']];

        yield 'a declared one, in capitals' => ['name', 'DESC', ['Caio', 'Bia', 'Ana'], ['column' => 'name', 'direction' => 'desc']];

        yield 'a declared one with no direction' => ['name', null, ['Ana', 'Bia', 'Caio'], ['column' => 'name', 'direction' => 'asc']];

        yield 'the default, the other way' => ['since', 'asc', ['Bia', 'Ana', 'Caio'], ['column' => 'since', 'direction' => 'asc']];

        yield 'one that does not exist' => ['price', 'asc', ...$default];

        yield 'a column that the list does not offer' => ['id', 'asc', ...$default];

        yield 'an attack' => ['name; DROP TABLE writers', 'asc', ...$default];

        yield 'a direction that does not exist' => ['since', 'up', ...$default];

        yield 'a list in the place of a name' => [['name'], ['asc'], ...$default];
    }

    #[Test]
    public function thePageSaysTheOrderInUse(): void
    {
        $page = CrudBuilder::for(Writer::class, 'writers')->sort('since', 'desc')->build('index', ['sort' => $this->order()->asked('price', 'asc')->toArray(), 'rows' => []]);

        self::assertStringContainsString('"sort":{"column":"since","direction":"desc"}', json_encode($page, JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[DataProvider('wrong')]
    public function aWrongDeclarationIsRefused(string $default, string $direction): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ListOrder(['name' => 'name'], $default, $direction);
    }

    /** @return iterable<string, array{string, string}> */
    public static function wrong(): iterable
    {
        yield 'a default that is not declared' => ['since', 'asc'];

        yield 'a direction that does not exist' => ['name', 'up'];
    }

    private function order(): ListOrder
    {
        return new ListOrder(['name' => 'name', 'since' => 'id'], 'since', 'desc');
    }
}
