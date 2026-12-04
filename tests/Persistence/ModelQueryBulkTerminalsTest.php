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
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Tests\Persistence\Fixture\Writer;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * paginate(), chunk() and lazy() eager load like get() does, and chunk() and
 * lazy() order by the key when the query has no order
 * (`Eloquent\Builder::chunk()` orders by the key, `with()` applies to every terminal).
 *
 * @internal
 */
#[CoversClass(ModelQuery::class)]
final class ModelQueryBulkTerminalsTest extends TestCase
{
    /** @var list<string> */
    private array $sql = [];

    private PDO $pdo;

    protected function setUp(): void
    {
        $pdo = new class('sqlite::memory:') extends PDO {
            /** @var list<string> */
            public array $log = [];

            public function prepare(string $query, array $options = []): false|PDOStatement
            {
                $this->log[] = $query;

                return parent::prepare($query, $options);
            }
        };
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE writers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $pdo->exec('CREATE TABLE books (id INTEGER PRIMARY KEY AUTOINCREMENT, writer_id INTEGER, title TEXT)');
        $pdo->exec("INSERT INTO writers (id, name) VALUES (3, 'C'), (1, 'A'), (2, 'B')");
        $pdo->exec("INSERT INTO books (writer_id, title) VALUES (1, 'x'), (2, 'y'), (3, 'z')");

        $this->pdo = $pdo;

        Model::setConnection(new PdoConnectionAdapter($pdo));
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function paginateEagerLoadsWith(): void
    {
        $page = Writer::query()->with('books')->orderBy('id')->paginate(1, 10);

        foreach ($page->items() as $writer) {
            self::assertTrue($writer->relationLoaded('books'));
        }
    }

    #[Test]
    public function chunkEagerLoadsWith(): void
    {
        $seen = 0;
        Writer::query()->with('books')->orderBy('id')->chunk(2, function ($writers) use (&$seen): void {
            foreach ($writers as $writer) {
                self::assertTrue($writer->relationLoaded('books'));
                ++$seen;
            }
        });

        self::assertSame(3, $seen);
    }

    #[Test]
    public function lazyEagerLoadsWithOneQueryPerChunk(): void
    {
        $before = count($this->pdo->log);
        $loaded = 0;
        foreach (Writer::query()->with('books')->orderBy('id')->lazy(2) as $writer) {
            $loaded += $writer->relationLoaded('books') ? 1 : 0;
        }

        self::assertSame(3, $loaded);
        // Two chunk reads (2 + 1 rows) and one books query per chunk.
        self::assertCount(4, array_slice($this->pdo->log, $before));
    }

    #[Test]
    public function chunkAndLazyOrderByTheKeyWhenNoOrderIsSet(): void
    {
        $before = count($this->pdo->log);
        $ids = [];
        Writer::query()->chunk(2, function ($writers) use (&$ids): void {
            foreach ($writers as $writer) {
                $ids[] = $writer->getKey();
            }
        });
        foreach (Writer::query()->lazy(2) as $writer) {
            $ids[] = $writer->getKey();
        }

        self::assertSame([1, 2, 3, 1, 2, 3], $ids);
        foreach (array_slice($this->pdo->log, $before) as $query) {
            self::assertMatchesRegularExpression('/ORDER BY .*id/i', $query);
        }
    }

    #[Test]
    public function chunkKeepsAnExplicitOrder(): void
    {
        $ids = [];
        Writer::query()->orderByDesc('id')->chunk(2, function ($writers) use (&$ids): void {
            foreach ($writers as $writer) {
                $ids[] = $writer->getKey();
            }
        });

        self::assertSame([3, 2, 1], $ids);
    }
}
