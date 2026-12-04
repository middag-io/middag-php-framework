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
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\Framework\Persistence\Query\QueryBuilder;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Unsafe queries the query builder and the PDO adapter refuse: an
 * unconditional record delete, an operator outside the allowlist and an
 * invalid identifier.
 *
 * @internal
 */
#[CoversClass(QueryBuilder::class)]
#[CoversClass(PdoConnectionAdapter::class)]
final class UnsafeQueryRefusalTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $this->pdo->exec("INSERT INTO users (name) VALUES ('a'), ('b')");
    }

    #[Test]
    public function theAdapterRefusesADeleteWithNoConditionsAndKeepsEveryRow(): void
    {
        try {
            (new PdoConnectionAdapter($this->pdo))->delete('users', []);
            self::fail('delete([]) must be refused');
        } catch (MiddagPersistenceException $middagPersistenceException) {
            self::assertStringContainsString('refusing to delete all rows', $middagPersistenceException->getMessage());
        }

        self::assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
    }

    #[Test]
    public function theBuilderRefusesAnOperatorOutsideTheAllowlist(): void
    {
        foreach (['like; DROP TABLE users', '= 1 OR 1=1 --', 'sleep', '', '<>>', 'IN', 'NOT IN', 'BETWEEN', 'IS', 'IS NOT'] as $operator) {
            try {
                QueryBuilder::for('users')->where('id', $operator, 1);
                self::fail(sprintf('operator "%s" must be refused', $operator));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        QueryBuilder::for('users')->join('roles', 'users.id', 'UNION SELECT', 'roles.user_id');
    }

    #[Test]
    #[DataProvider('invalidIdentifiers')]
    public function theBuilderRefusesAnInvalidIdentifier(string $identifier): void
    {
        $refused = 0;
        foreach ([
            static fn (): QueryBuilder => QueryBuilder::for($identifier),
            static fn (): QueryBuilder => QueryBuilder::for('users')->where($identifier, 1),
            static fn (): QueryBuilder => QueryBuilder::for('users')->orderBy($identifier),
            static fn (): QueryBuilder => QueryBuilder::for('users')->groupBy($identifier),
            static fn (): QueryBuilder => QueryBuilder::for('users')->whereIn($identifier, [1]),
            static fn (): QueryBuilder => QueryBuilder::for('users')->select($identifier),
        ] as $call) {
            try {
                $call();
            } catch (InvalidArgumentException) {
                ++$refused;
            }
        }

        self::assertSame(6, $refused);
    }

    #[Test]
    #[DataProvider('invalidIdentifiers')]
    public function theAdapterRefusesAnInvalidIdentifierAndWritesNothing(string $identifier): void
    {
        $adapter = new PdoConnectionAdapter($this->pdo);
        $refused = 0;

        foreach ([
            static fn (): int => $adapter->insert($identifier, ['name' => 'x']),
            static fn (): int => $adapter->insert('users', [$identifier => 'x']),
            static fn () => $adapter->update('users', ['id' => 1, $identifier => 'x']),
            static fn () => $adapter->delete('users', [$identifier => 'x']),
            static fn (): ?array => $adapter->find('users', [$identifier => 'x']),
        ] as $call) {
            try {
                $call();
            } catch (InvalidArgumentException) {
                ++$refused;
            }
        }

        self::assertSame(5, $refused);
        self::assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidIdentifiers(): iterable
    {
        yield 'quote' => ["name'; DROP TABLE users; --"];

        yield 'space' => ['name OR 1=1'];

        yield 'comment' => ['name--'];

        yield 'paren' => ['name)'];

        yield 'empty' => [''];

        yield 'leading digit' => ['1name'];
    }
}
