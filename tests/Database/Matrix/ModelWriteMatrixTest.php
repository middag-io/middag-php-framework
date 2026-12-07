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

use Middag\Framework\Database\Enum\Capability;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\Query\QueryBuilder;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FW-013 on a real server: save() writes only the dirty attributes, so two
 * copies that change different columns keep both writes, and updateOrInsert()
 * changes one row where the engine accepts a limit on UPDATE.
 *
 * @internal
 */
#[CoversNothing]
final class ModelWriteMatrixTest extends TestCase
{
    private const string TABLE = 'middag_matrix_profiles';

    private PdoConnectionAdapter $connection;

    protected function setUp(): void
    {
        MatrixConnection::requireDsn();
        $pdo = MatrixConnection::pdo();
        $pdo->exec('DROP TABLE IF EXISTS ' . self::TABLE);

        $key = MatrixConnection::driver() === 'pgsql' ? 'id SERIAL PRIMARY KEY' : 'id INT AUTO_INCREMENT PRIMARY KEY';
        $pdo->exec(sprintf('CREATE TABLE %s (%s, name VARCHAR(40), city VARCHAR(40), age INT)', self::TABLE, $key));
        $pdo->exec('INSERT INTO ' . self::TABLE . " (name, city, age) VALUES ('Ada', 'London', 36), ('Twin', 'Rome', 1), ('Twin', 'Rome', 2)");

        $this->connection = new PdoConnectionAdapter($pdo);
        Model::setConnection($this->connection);
    }

    protected function tearDown(): void
    {
        Model::resetSlot();

        if (MatrixConnection::dsn() !== null) {
            MatrixConnection::pdo()->exec('DROP TABLE IF EXISTS ' . self::TABLE);
        }
    }

    #[Test]
    public function twoCopiesThatChangeDifferentColumnsKeepBothWrites(): void
    {
        $first = MatrixProfile::findOrFail(1);
        $second = MatrixProfile::findOrFail(1);

        $first->name = 'Ada L.';
        $first->save();

        $second->city = 'Paris';
        $second->save();

        $row = $this->row(1);
        self::assertSame('Ada L.', $row['name']);
        self::assertSame('Paris', $row['city']);
    }

    #[Test]
    public function aSaveWithNothingDirtyLeavesAnotherWriteInPlace(): void
    {
        $copy = MatrixProfile::findOrFail(1);
        $this->connection->execute('UPDATE ' . self::TABLE . " SET city = 'Oslo' WHERE id = 1");

        $copy->save();

        self::assertSame('Oslo', $this->row(1)['city']);
    }

    #[Test]
    public function updateOrInsertChangesOneRowWhereTheEngineLimitsAnUpdate(): void
    {
        QueryBuilder::on($this->connection, self::TABLE)->updateOrInsert(['name' => 'Twin'], ['city' => 'Milan']);

        $milan = (int) MatrixConnection::pdo()->query('SELECT COUNT(*) FROM ' . self::TABLE . " WHERE city = 'Milan'")->fetchColumn();
        $expected = $this->connection->supports(Capability::UpdateLimit) ? 1 : 2;

        self::assertSame($expected, $milan);
        self::assertSame(MatrixConnection::driver() === 'mysql', $this->connection->supports(Capability::UpdateLimit));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id): array
    {
        $statement = MatrixConnection::pdo()->prepare('SELECT name, city FROM ' . self::TABLE . ' WHERE id = ?');
        $statement->execute([$id]);

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return $row;
    }
}

final class MatrixProfile extends Model
{
    protected string $table = 'middag_matrix_profiles';
}
