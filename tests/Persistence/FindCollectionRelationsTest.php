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
use Middag\Framework\Persistence\Relation\BelongsToMany;
use Middag\Framework\Persistence\Relation\HasOne;
use Middag\Framework\Tests\Persistence\Fixture\Bio;
use Middag\Framework\Tests\Persistence\Fixture\Book;
use Middag\Framework\Tests\Persistence\Fixture\Writer;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FW-013: Eloquent parity for Collection::contains(), Builder::find() eager
 * loading and re-resolving a Relation.
 *
 * @internal
 */
#[CoversClass(Collection::class)]
#[CoversClass(ModelQuery::class)]
#[CoversClass(BelongsToMany::class)]
final class FindCollectionRelationsTest extends TestCase
{
    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE writers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $pdo->exec('CREATE TABLE books (id INTEGER PRIMARY KEY AUTOINCREMENT, writer_id INTEGER, title TEXT)');
        $pdo->exec('CREATE TABLE bios (id INTEGER PRIMARY KEY AUTOINCREMENT, writer_id INTEGER, summary TEXT)');
        $pdo->exec('CREATE TABLE topics (id INTEGER PRIMARY KEY AUTOINCREMENT, label TEXT)');
        $pdo->exec('CREATE TABLE book_topic (book_id INTEGER, topic_id INTEGER)');
        $pdo->exec("INSERT INTO writers (name) VALUES ('Ada'), ('Linus')");
        $pdo->exec("INSERT INTO books (writer_id, title) VALUES (1, 'Analytical'), (1, 'Notes'), (2, 'Kernel')");
        $pdo->exec("INSERT INTO bios (writer_id, summary) VALUES (1, 'Mathematician')");
        $pdo->exec("INSERT INTO topics (label) VALUES ('Math'), ('OS')");
        $pdo->exec('INSERT INTO book_topic (book_id, topic_id) VALUES (1, 1), (1, 2), (3, 2)');

        Model::setConnection(new PdoConnectionAdapter($pdo));
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function containsWithAScalarMatchesAModelKey(): void
    {
        $books = Book::query()->orderBy('id')->get();

        self::assertTrue($books->contains(1));
        self::assertTrue($books->contains('2'));
        self::assertFalse($books->contains(99));
        self::assertTrue($books->contains($books->first()));
    }

    #[Test]
    public function containsKeepsTheLooseComparisonForNonModelItems(): void
    {
        $plain = new Collection([1, 'b', 3]);

        self::assertTrue($plain->contains('3'));
        self::assertFalse($plain->contains(9));
    }

    #[Test]
    public function findAppliesEagerLoads(): void
    {
        $writer = Writer::query()->with('books')->find(1);

        self::assertNotNull($writer);
        self::assertTrue($writer->relationLoaded('books'));
        self::assertCount(2, $writer->getRelation('books'));
    }

    #[Test]
    public function findAppliesTheModelsWithDefault(): void
    {
        $model = new class extends Model {
            protected string $table = 'writers';

            /** @var list<string> */
            protected array $with = ['bio'];

            public function bio(): HasOne
            {
                return $this->hasOne(Bio::class, 'writer_id');
            }
        };

        $found = $model::find(1);

        self::assertNotNull($found);
        self::assertTrue($found->relationLoaded('bio'));
    }

    #[Test]
    public function aBelongsToManyCanBeResolvedTwice(): void
    {
        $book = Book::find(1);
        self::assertNotNull($book);

        $relation = $book->topics();
        $first = $relation->getResults();
        $second = $relation->getResults();

        self::assertCount(2, $first);
        self::assertCount(2, $second);
    }

    #[Test]
    public function otherRelationsCanBeResolvedTwice(): void
    {
        $writer = Writer::find(1);
        self::assertNotNull($writer);
        $books = $writer->books();
        $bio = $writer->bio();

        self::assertCount(2, $books->getResults());
        self::assertCount(2, $books->getResults());
        self::assertNotNull($bio->getResults());
        self::assertNotNull($bio->getResults());

        $book = Book::find(1);
        self::assertNotNull($book);
        $owner = $book->writer();
        self::assertNotNull($owner->getResults());
        self::assertNotNull($owner->getResults());
    }
}
