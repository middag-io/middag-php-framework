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

use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Collection;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Model paging over a join whose tables both have an `id`, against a real
 * server: the default order must name the key with its table. Skipped without
 * MIDDAG_TEST_DSN.
 *
 * @internal
 */
#[CoversNothing]
final class JoinedPagingMatrixTest extends TestCase
{
    protected function setUp(): void
    {
        MatrixConnection::requireDsn();

        $pdo = MatrixConnection::pdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->drop($pdo);

        $pdo->exec($this->ddl('middag_jp_writers', 'name VARCHAR(40)'));
        $pdo->exec($this->ddl('middag_jp_books', 'writer_id INT, title VARCHAR(40)'));
        $pdo->exec("INSERT INTO middag_jp_writers (name) VALUES ('Ada'), ('Linus')");
        $pdo->exec("INSERT INTO middag_jp_books (writer_id, title) VALUES (1, 'A'), (1, 'B'), (2, 'C')");

        Model::setConnection(new PdoConnectionAdapter(MatrixConnection::pdo()));
    }

    protected function tearDown(): void
    {
        Model::resetSlot();

        if (MatrixConnection::dsn() !== null) {
            $this->drop(MatrixConnection::pdo());
        }
    }

    #[Test]
    public function chunkAndLazyOnAJoinOrderByTheQualifiedKey(): void
    {
        $join = static fn (): ModelQuery => JoinedPagingWriter::query()
            ->select('middag_jp_writers.name')
            ->join('middag_jp_books', 'middag_jp_books.writer_id', '=', 'middag_jp_writers.id');

        $chunked = [];
        $join()->chunk(2, static function (Collection $batch) use (&$chunked): void {
            foreach ($batch as $row) {
                $chunked[] = $row->name;
            }
        });

        $lazy = [];
        foreach ($join()->lazy(2) as $row) {
            $lazy[] = $row->name;
        }

        self::assertSame(['Ada', 'Ada', 'Linus'], $chunked);
        self::assertSame(['Ada', 'Ada', 'Linus'], $lazy);
    }

    private function ddl(string $table, string $columns): string
    {
        $key = MatrixConnection::driver() === 'pgsql'
            ? 'id SERIAL PRIMARY KEY'
            : 'id INT AUTO_INCREMENT PRIMARY KEY';

        return sprintf('CREATE TABLE %s (%s, %s)', $table, $key, $columns);
    }

    private function drop(PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS middag_jp_books');
        $pdo->exec('DROP TABLE IF EXISTS middag_jp_writers');
    }
}

final class JoinedPagingWriter extends Model
{
    protected string $table = 'middag_jp_writers';
}
