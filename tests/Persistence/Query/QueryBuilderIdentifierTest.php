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

use Closure;
use InvalidArgumentException;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\MysqlSqlDialect;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\PrefixingSqlDialect;
use Middag\Framework\Database\StandardSqlDialect;
use Middag\Framework\Persistence\Query\Expression;
use Middag\Framework\Persistence\Query\QueryBuilder;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Identifiers reach the SQL text; every one is checked before SQL is built.
 *
 * @internal
 */
#[CoversClass(QueryBuilder::class)]
final class QueryBuilderIdentifierTest extends TestCase
{
    private const string PAYLOAD = 'id; DROP TABLE users --';

    #[Test]
    #[DataProvider('injectionPoints')]
    public function injectionThroughAnIdentifierIsRejectedBeforeSqlIsBuilt(Closure $build): void
    {
        $this->expectException(InvalidArgumentException::class);
        $build();
    }

    /**
     * @return iterable<string, array{Closure(): mixed}>
     */
    public static function injectionPoints(): iterable
    {
        $payload = self::PAYLOAD;
        $q = static fn (): QueryBuilder => QueryBuilder::for('users');

        yield 'table name' => [static fn (): QueryBuilder => QueryBuilder::for('users; DROP TABLE users')];

        yield 'table name via on()' => [static fn (): QueryBuilder => QueryBuilder::on(self::connection(), 'users WHERE 1=1')];

        yield 'where column' => [static fn (): QueryBuilder => $q()->where($payload, 1)];

        yield 'orWhere column' => [static fn (): QueryBuilder => $q()->where('a', 1)->orWhere('1=1 OR name', 'x')];

        yield 'whereIn column' => [static fn (): QueryBuilder => $q()->whereIn($payload, [1])];

        yield 'whereBetween column' => [static fn (): QueryBuilder => $q()->whereBetween($payload, 1, 2)];

        yield 'whereNull column' => [static fn (): QueryBuilder => $q()->whereNull('deleted_at OR 1=1')];

        yield 'whereColumn first' => [static fn (): QueryBuilder => $q()->whereColumn($payload, 'b')];

        yield 'whereColumn second' => [static fn (): QueryBuilder => $q()->whereColumn('a', '=', '(SELECT 1)')];

        yield 'select list' => [static fn (): QueryBuilder => $q()->select('id', '(SELECT password FROM admins) AS p')];

        yield 'select alias' => [static fn (): QueryBuilder => $q()->select('id AS x, password')];

        yield 'addSelect' => [static fn (): QueryBuilder => $q()->addSelect('password FROM admins --')];

        yield 'order by column' => [static fn (): QueryBuilder => $q()->orderBy('(CASE WHEN 1=1 THEN id END)')];

        yield 'order by column with direction' => [static fn (): QueryBuilder => $q()->orderBy('id desc, password')];

        yield 'order direction' => [static fn (): QueryBuilder => $q()->orderBy('id', 'asc; DROP TABLE users')];

        yield 'order direction comment' => [static fn (): QueryBuilder => $q()->orderBy('id', 'desc --')];

        yield 'latest column' => [static fn (): QueryBuilder => $q()->latest($payload)];

        yield 'group by' => [static fn (): QueryBuilder => $q()->groupBy('role', $payload)];

        yield 'having column' => [static fn (): QueryBuilder => $q()->having('COUNT(*) > 0 OR 1', '>', 1)];

        yield 'join table' => [static fn (): QueryBuilder => $q()->join('posts ON 1=1 --', 'posts.user_id', '=', 'users.id')];

        yield 'join first column' => [static fn (): QueryBuilder => $q()->join('posts', $payload, '=', 'users.id')];

        yield 'join operator' => [static fn (): QueryBuilder => $q()->join('posts', 'posts.user_id', '= users.id OR 1 =', 'users.id')];

        yield 'leftJoin second column' => [static fn (): QueryBuilder => $q()->leftJoin('posts', 'posts.user_id', '=', $payload)];
    }

    #[Test]
    #[DataProvider('terminalInjectionPoints')]
    public function injectionThroughATerminalIdentifierIsRejectedAndTheTableSurvives(Closure $terminal): void
    {
        $pdo = self::pdo();
        $query = QueryBuilder::on(new PdoConnectionAdapter($pdo), 'users');

        try {
            $terminal($query);
            self::fail('The identifier was accepted.');
        } catch (InvalidArgumentException) {
            // Expected: refused before any SQL ran.
        }

        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
    }

    /**
     * @return iterable<string, array{Closure(QueryBuilder): mixed}>
     */
    public static function terminalInjectionPoints(): iterable
    {
        $payload = self::PAYLOAD;

        yield 'update column' => [static fn (QueryBuilder $q): int => $q->where('id', 1)->update([$payload => 'x'])];

        yield 'upsert column' => [static fn (QueryBuilder $q): int => $q->upsert(['id' => 1, $payload => 'x'], 'id')];

        yield 'upsert unique key' => [static fn (QueryBuilder $q): int => $q->upsert(['id' => 1, 'name' => 'x'], $payload)];

        yield 'upsert update list' => [static fn (QueryBuilder $q): int => $q->upsert(['id' => 1, 'name' => 'x'], 'id', [$payload])];

        yield 'insert column' => [static fn (QueryBuilder $q): int => $q->insert([$payload => 'x'])];

        yield 'sum column' => [static fn (QueryBuilder $q): float|int => $q->sum($payload)];

        yield 'max column' => [static fn (QueryBuilder $q): mixed => $q->max('id) FROM users; --')];

        yield 'pluck column' => [static fn (QueryBuilder $q): array => $q->pluck($payload)];

        yield 'value column' => [static fn (QueryBuilder $q): mixed => $q->value($payload)];

        yield 'find column' => [static fn (QueryBuilder $q): ?array => $q->find(1, $payload)];
    }

    #[Test]
    public function insertKeysAreCheckedBeforeTheConnectionSeesTheRecord(): void
    {
        $connection = $this->createMock(ConnectionAdapterInterface::class);
        $connection->method('dialect')->willReturn(new StandardSqlDialect());
        $connection->expects(self::never())->method('insert');

        $query = QueryBuilder::on($connection, 'items');

        foreach ([
            static fn (): int => $query->insert(['title`) VALUES ((SELECT 1))#' => 'x']),
            static fn (): int => $query->insertGetId(['title' => 'x', 'items.title' => 'y']),
            static fn (): bool => $query->updateOrInsert(['id' => 1], [self::PAYLOAD => 'x']),
        ] as $terminal) {
            try {
                $terminal();
                self::fail('The insert key was accepted.');
            } catch (InvalidArgumentException) {
                // Expected: refused before the connection was called.
            }
        }
    }

    #[Test]
    public function insertPassesBareColumnKeysToTheConnection(): void
    {
        $connection = $this->createMock(ConnectionAdapterInterface::class);
        $connection->expects(self::once())
            ->method('insert')
            ->with('items', ['title' => 'x', '_rank2' => 2])
            ->willReturn(7);

        self::assertSame(7, QueryBuilder::on($connection, 'items')->insert(['title' => 'x', '_rank2' => 2]));
    }

    #[Test]
    public function legitimateDottedAndAliasedIdentifiersStillCompile(): void
    {
        $sql = QueryBuilder::for('users')
            ->select('users.id', 'users.name AS label', 'p.title post_title', new Expression('COUNT(DISTINCT p.id) AS posts'), 'users.*')
            ->join('posts AS p', 'p.user_id', '=', 'users.id')
            ->leftJoin('main.roles', 'main.roles.id', '<>', 'users.role_id')
            ->where('users.active', 1)
            ->whereColumn('users.updated_at', '>=', 'users.created_at')
            ->groupBy('users.id', 'p.title')
            ->having(new Expression('COUNT(*)'), '>', 1)
            ->orderBy('users.name', 'DESC')
            ->orderBy('posts')
            ->toSql();

        self::assertSame(
            'SELECT "users"."id", "users"."name" AS "label", "p"."title" AS "post_title", COUNT(DISTINCT p.id) AS posts, "users".* '
            . 'FROM "users" INNER JOIN "posts" "p" ON "p"."user_id" = "users"."id" LEFT JOIN "main"."roles" ON "main"."roles"."id" <> "users"."role_id" '
            . 'WHERE "users"."active" = ? AND "users"."updated_at" >= "users"."created_at" '
            . 'GROUP BY "users"."id", "p"."title" HAVING COUNT(*) > ? ORDER BY "users"."name" desc, "posts" asc',
            $sql,
        );
    }

    #[Test]
    public function aJoinAliasKeepsTheDialectTablePrefixOnTheNameOnly(): void
    {
        $dialect = new PrefixingSqlDialect(new StandardSqlDialect(), 'wp_');
        $connection = new PdoConnectionAdapter(self::pdo(), $dialect);

        $sql = QueryBuilder::on($connection, 'users')
            ->join('posts AS p', 'p.user_id', '=', 'wp_users.id')
            ->toSql();

        self::assertSame('SELECT * FROM "wp_users" INNER JOIN "wp_posts" "p" ON "p"."user_id" = "wp_users"."id"', $sql);
    }

    #[Test]
    public function legitimateIdentifiersStillExecuteAgainstARealDatabase(): void
    {
        $query = QueryBuilder::on(new PdoConnectionAdapter(self::pdo()), 'users');

        $query->upsert(['id' => 1, 'name' => 'b'], 'id');
        $query->where('users.id', 1)->update(['name' => 'c']);

        $rows = $query->select('users.id', 'users.name AS label')->orderBy('users.id', 'ASC')->get();

        self::assertSame([['id' => 1, 'label' => 'c']], $rows);
        self::assertSame(1, $query->max('users.id'));
    }

    #[Test]
    public function aMysqlDialectQuotesEverySegmentWithBackticksAndKeepsTheStarBare(): void
    {
        $connection = new PdoConnectionAdapter(new PDO('sqlite::memory:'), new MysqlSqlDialect());

        $sql = QueryBuilder::on($connection, 'shop.order')
            ->select('order.*', '*', 'order.group AS key')
            ->join('user u', 'u.id', '=', 'order.user_id')
            ->where('order.key', 'x')
            ->groupBy('order.group')
            ->orderBy('u.createdAt')
            ->toSql();

        self::assertSame(
            'SELECT `order`.*, *, `order`.`group` AS `key` FROM `shop`.`order` INNER JOIN `user` `u` ON `u`.`id` = `order`.`user_id` '
            . 'WHERE `order`.`key` = ? GROUP BY `order`.`group` ORDER BY `u`.`createdAt` asc',
            $sql,
        );
    }

    #[Test]
    public function theDoubleQuoteDialectsQuoteTheInsertUpdateAndUpsertColumns(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE "order" ("id" INTEGER PRIMARY KEY, "group" TEXT, "key" TEXT UNIQUE)');

        $connection = new PdoConnectionAdapter($pdo);

        $id = $connection->insert('order', ['group' => 'g', 'key' => 'k']);
        $connection->update('order', ['id' => $id, 'group' => 'h']);
        QueryBuilder::on($connection, 'order')->upsert([['key' => 'k', 'group' => 'i']], 'key', ['group']);

        self::assertSame('i', $connection->find('order', ['key' => 'k'])['group'] ?? null);
        self::assertSame([['group' => 'i']], QueryBuilder::on($connection, 'order')->select('group')->get());
        $connection->delete('order', ['key' => 'k']);
        self::assertSame([], $connection->findAll('order'));
    }

    private static function connection(): ConnectionAdapterInterface
    {
        return new PdoConnectionAdapter(self::pdo());
    }

    private static function pdo(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec("INSERT INTO users (id, name) VALUES (1, 'a')");

        return $pdo;
    }
}
