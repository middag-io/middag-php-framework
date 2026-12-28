<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database\Matrix;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Exception\MiddagDuplicateRecordException;
use Middag\Framework\Exception\MiddagPersistenceException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Each constraint that a write can break, and the one of them that says that the
 * record is already there. The names of the table and of its columns have the
 * word "unique", which the message of the database repeats. The same cases run
 * on SQLite and, in the database matrix, on each server.
 *
 * @internal
 */
trait BrokenConstraintCases
{
    /**
     * @param class-string $expected
     */
    #[Test]
    #[DataProvider('brokenConstraints')]
    public function onlyARepeatedKeyIsADuplicate(string $statement, string $expected): void
    {
        $connection = $this->connectionWithConstraints();

        try {
            $connection->execute($statement);
            self::fail('The write was accepted.');
        } catch (MiddagPersistenceException $middagPersistenceException) {
            self::assertSame($expected, $middagPersistenceException::class);
        }
    }

    /**
     * @return iterable<string, array{string, class-string}>
     */
    public static function brokenConstraints(): iterable
    {
        yield 'a repeated primary key' => ["INSERT INTO middag_unique_child (id, parent_id, email, seats) VALUES (1, 1, 'b@example.org', 1)", MiddagDuplicateRecordException::class];

        yield 'a repeated unique key' => ["INSERT INTO middag_unique_child (id, parent_id, email, seats) VALUES (2, 1, 'a@example.org', 1)", MiddagDuplicateRecordException::class];

        yield 'a missing required value' => ['INSERT INTO middag_unique_child (id, parent_id, email, seats) VALUES (2, 1, NULL, 1)', MiddagPersistenceException::class];

        yield 'a parent that does not exist' => ["INSERT INTO middag_unique_child (id, parent_id, email, seats) VALUES (2, 9, 'b@example.org', 1)", MiddagPersistenceException::class];

        yield 'a value that a check refuses' => ["INSERT INTO middag_unique_child (id, parent_id, email, seats) VALUES (2, 1, 'b@example.org', 0)", MiddagPersistenceException::class];
    }

    abstract private function connection(): ConnectionAdapterInterface;

    private function connectionWithConstraints(): ConnectionAdapterInterface
    {
        $connection = $this->connection();
        $this->dropConstraintTables($connection);
        $connection->execute('CREATE TABLE middag_unique_parent (id INTEGER NOT NULL PRIMARY KEY)');
        $connection->execute('CREATE TABLE middag_unique_child (id INTEGER NOT NULL PRIMARY KEY, parent_id INTEGER NOT NULL, email VARCHAR(50) NOT NULL UNIQUE, seats INTEGER NOT NULL, CHECK (seats > 0), FOREIGN KEY (parent_id) REFERENCES middag_unique_parent (id))');
        $connection->execute('INSERT INTO middag_unique_parent (id) VALUES (1)');
        $connection->execute("INSERT INTO middag_unique_child (id, parent_id, email, seats) VALUES (1, 1, 'a@example.org', 1)");

        return $connection;
    }

    private function dropConstraintTables(ConnectionAdapterInterface $connection): void
    {
        $connection->execute('DROP TABLE IF EXISTS middag_unique_child');
        $connection->execute('DROP TABLE IF EXISTS middag_unique_parent');
    }
}
