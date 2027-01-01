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

use Middag\Framework\Database\Enum\Capability;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Exception\MiddagNotFoundException;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Persistence\Query\QueryBuilder;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * FW-013 on a real server: save() writes only the dirty attributes, so two
 * copies that change different columns keep both writes, and updateOrInsert()
 * changes one row where the engine accepts a limit on UPDATE.
 *
 * @internal
 */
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

    /**
     * Inside a transaction that already read the row, another connection gives
     * it to someone else: the write says so, and does not answer that it wrote.
     */
    #[Test]
    #[TestWith(['save'])]
    #[TestWith(['delete'])]
    public function aRowThatAnotherConnectionTookIsNotAnsweredAsWritten(string $write): void
    {
        MatrixProfile::addGlobalScope('city', static fn (ModelQuery $q): ModelQuery => $q->where('city', 'London'));
        $another = MatrixConnection::pdo();

        $refused = null;

        try {
            $this->connection->transaction(function () use ($another, $write): void {
                $profile = MatrixProfile::findOrFail(1);
                $another->exec('UPDATE ' . self::TABLE . " SET city = 'Oslo' WHERE id = 1");
                $profile->name = 'Ada L.';
                $profile->{$write}();
            });
        } catch (Throwable $thrown) {
            $refused = $thrown;
        }

        // MariaDB 11.8 refuses the write itself: the row changed since the
        // transaction read it. The others count no row, and the library says so.
        self::assertNotNull($refused, 'The write was answered as done.');

        if (!str_contains($refused->getMessage() . $refused->getPrevious()?->getMessage(), 'Record has changed')) {
            self::assertInstanceOf(MiddagNotFoundException::class, $refused->getPrevious() ?? $refused);
        }

        self::assertSame('Ada', $this->row(1)['name']);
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
