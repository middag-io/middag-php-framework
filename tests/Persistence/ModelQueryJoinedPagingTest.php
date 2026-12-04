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

use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Collection;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Tests\Persistence\Fixture\Writer;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * chunk() and lazy() order an unordered query by the model key; on a join whose
 * tables both have that column the key is qualified with the table, as
 * Eloquent's enforceOrderBy() does with getQualifiedKeyName().
 *
 * @internal
 */
#[CoversClass(ModelQuery::class)]
final class ModelQueryJoinedPagingTest extends TestCase
{
    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE writers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $pdo->exec('CREATE TABLE books (id INTEGER PRIMARY KEY AUTOINCREMENT, writer_id INTEGER, title TEXT)');
        $pdo->exec("INSERT INTO writers (name) VALUES ('Ada'), ('Linus')");
        $pdo->exec("INSERT INTO books (writer_id, title) VALUES (1, 'Analytical'), (1, 'Notes'), (2, 'Kernel')");

        Model::setConnection(new PdoConnectionAdapter($pdo));
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function chunkOnAJoinOrdersByTheQualifiedKey(): void
    {
        $names = [];
        Writer::query()
            ->select('writers.name')
            ->join('books', 'books.writer_id', '=', 'writers.id')
            ->chunk(2, static function (Collection $batch) use (&$names): void {
                foreach ($batch as $row) {
                    $names[] = $row->name;
                }
            });

        self::assertSame(['Ada', 'Ada', 'Linus'], $names);
    }

    #[Test]
    public function lazyOnAJoinOrdersByTheQualifiedKey(): void
    {
        $names = [];
        foreach (Writer::query()
            ->select('writers.name')
            ->join('books', 'books.writer_id', '=', 'writers.id')
            ->lazy(2) as $row) {
            $names[] = $row->name;
        }

        self::assertSame(['Ada', 'Ada', 'Linus'], $names);
    }
}
