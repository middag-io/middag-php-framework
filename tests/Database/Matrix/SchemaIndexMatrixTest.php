<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database\Matrix;

use Middag\Framework\Database\Conformance\SchemaIndexConformanceTestCase;
use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter;
use Middag\Framework\Database\Schema\MysqlSchemaBuilderAdapter;
use Middag\Framework\Exception\MiddagPersistenceException;
use PHPUnit\Framework\Attributes\Test;

/**
 * The kit of the indexes over a real server: the MySQL adapter in MySQL and MariaDB,
 * and the DBAL one in PostgreSQL. Skipped without MIDDAG_TEST_DSN.
 *
 * @internal
 */
final class SchemaIndexMatrixTest extends SchemaIndexConformanceTestCase
{
    /** `TITLE(8)` covers a part of the column, and is still an index over it. */
    #[Test]
    public function anIndexOverAPartOfAColumnIsDroppedByTheNameOfTheColumn(): void
    {
        if (MatrixConnection::driver() === 'pgsql') {
            self::markTestSkipped('PostgreSQL has no index over a part of a column.');
        }

        $adapter = $this->createAdapter();
        $table = 'mfw_kit_' . bin2hex(random_bytes(6));
        $adapter->createTable(['name' => $table, 'columns' => [['name' => 'Title', 'type' => 'varchar', 'length' => 100]]]);

        try {
            MatrixConnection::pdo()->exec(sprintf('CREATE INDEX part ON %s (Title(8))', $table));
            self::assertTrue($adapter->indexExistsOnColumns($table, ['Title']));
            $adapter->dropIndex($table, 'part', ['title']);
            self::assertFalse($adapter->indexExistsOnColumns($table, ['Title']));
        } finally {
            $adapter->dropTable($table);
        }
    }

    /** DBAL says that the first one is over `b`, and does not see the second one. */
    #[Test]
    public function anIndexWithAnExpressionIsNotTakenForOneOverTheOtherColumns(): void
    {
        if (MatrixConnection::driver() !== 'pgsql') {
            self::markTestSkipped('The other databases say that the index has an expression.');
        }

        $adapter = $this->createAdapter();
        $table = 'mfw_kit_' . bin2hex(random_bytes(6));
        $adapter->createTable(['name' => $table, 'columns' => [['name' => 'a', 'type' => 'varchar', 'length' => 100], ['name' => 'b', 'type' => 'int']]]);
        $pdo = MatrixConnection::pdo();

        try {
            foreach (['mixed' => ['lower(a), b', 'b', 'an expression, b'], 'alone' => ['lower(a)', 'a', 'an expression']] as $index => [$over, $said, $covers]) {
                $pdo->exec("CREATE INDEX {$table}_{$index} ON {$table} ({$over})");
                $message = '';

                try {
                    $adapter->dropIndex($table, $index, [$said]);
                } catch (MiddagPersistenceException $refusal) {
                    $message = $refusal->getMessage();
                }

                self::assertStringContainsString("covers ({$covers}), and not ({$said}): nothing was dropped", $message);
                self::assertSame(1, (int) $pdo->query("SELECT count(*) FROM pg_indexes WHERE indexname = '{$table}_{$index}'")->fetchColumn());
            }
        } finally {
            $adapter->dropTable($table);
        }
    }

    /** MySQL has the names of the indexes in each table, so the bare name is the one there. */
    #[Test]
    public function anIndexThatHasNotTheNameOfTheTableIsRefusedOrDroppedAndNeverPassedOver(): void
    {
        $adapter = $this->createAdapter();
        $table = 'mfw_kit_' . bin2hex(random_bytes(6));
        $index = 'by_' . $table;
        $adapter->createTable(['name' => $table, 'columns' => [['name' => 'id', 'type' => 'int', 'notnull' => true], ['name' => 'a', 'type' => 'int'], ['name' => 'b', 'type' => 'int'], ['name' => 'Big', 'type' => 'int']], 'keys' => [['type' => 'primary', 'fields' => ['id']]]]);
        $message = '';

        try {
            MatrixConnection::pdo()->exec("CREATE INDEX {$index} ON {$table} (a, b)");

            if (MatrixConnection::driver() === 'pgsql') {
                $adapter->dropIndex($table, 'primary', ['id']);
                $adapter->dropIndex($table, $index, ['b', 'a']);

                // The case of a name counts there, so `big` is another column.
                MatrixConnection::pdo()->exec("CREATE INDEX {$index}_big ON {$table} (\"Big\")");
                $adapter->dropIndex($table, $index . '_big', ['big']);
            }

            try {
                $adapter->dropIndex($table, $index, ['a', 'b']);
            } catch (MiddagPersistenceException $refusal) {
                $message = $refusal->getMessage();
            }

            self::assertSame(MatrixConnection::driver() === 'pgsql', str_contains($message, "has the name \"{$index}\", and not \"{$table}_{$index}\""));
            self::assertSame($message !== '', $adapter->indexExistsOnColumns($table, ['a', 'b']));
            self::assertTrue($adapter->indexExistsOnColumns($table, ['id']));
        } finally {
            $adapter->dropTable($table);
        }
    }

    protected function createAdapter(): SchemaBuilderAdapterInterface
    {
        return MatrixConnection::driver() === 'pgsql'
            ? new DbalSchemaBuilderAdapter(MatrixConnection::dbal())
            : new MysqlSchemaBuilderAdapter(new PdoConnectionAdapter(MatrixConnection::pdo()));
    }
}
