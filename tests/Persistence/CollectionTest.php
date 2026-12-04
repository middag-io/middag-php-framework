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

use ArrayObject;
use LogicException;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Collection;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Persistence\Fixture\Book;
use Middag\Framework\Tests\Persistence\Fixture\Shelf;
use Middag\Framework\Tests\Persistence\Fixture\ShelfWriter;
use Middag\Framework\Tests\Persistence\Fixture\ShelvedBook;
use Middag\Framework\Tests\Persistence\Fixture\Topic;
use Middag\Framework\Tests\Persistence\Fixture\Writer;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Where a Collection comes from (FW-013): all(), get(), chunk(), the to-many
 * relations and the newCollection() hook; and what it is (immutable, not an
 * ArrayObject).
 *
 * @internal
 */
#[CoversClass(Collection::class)]
#[CoversClass(Model::class)]
final class CollectionTest extends TestCase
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
        $pdo->exec("INSERT INTO topics (label) VALUES ('Math'), ('OS')");
        $pdo->exec('INSERT INTO book_topic (book_id, topic_id) VALUES (1, 1), (1, 2), (3, 2)');

        Model::setConnection(new PdoConnectionAdapter($pdo));
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function allAndGetReturnACollectionOfModels(): void
    {
        $all = Book::all();
        $got = Book::query()->orderBy('id')->get();

        foreach ([$all, $got] as $collection) {
            self::assertInstanceOf(Collection::class, $collection);
            self::assertCount(3, $collection);
            self::assertContainsOnlyInstancesOf(Book::class, $collection);
        }

        self::assertSame(['Analytical', 'Notes', 'Kernel'], $got->pluck('title')->all());
        self::assertSame([], Book::query()->where('id', 999)->get()->all());
    }

    #[Test]
    public function chunkHandsEachBatchToTheCallbackAsACollection(): void
    {
        $sizes = [];
        Book::query()->orderBy('id')->chunk(2, function (Collection $batch) use (&$sizes): bool {
            self::assertContainsOnlyInstancesOf(Book::class, $batch);
            $sizes[] = $batch->count();

            return true;
        });

        self::assertSame([2, 1], $sizes);
    }

    #[Test]
    public function theToManyRelationsReturnCollections(): void
    {
        $writer = Writer::findOrFail(1);
        self::assertInstanceOf(Collection::class, $writer->books);
        self::assertCount(2, $writer->books);

        $eager = Writer::query()->orderBy('id')->with('books')->get();
        self::assertInstanceOf(Collection::class, $eager[0]->getRelation('books'));
        self::assertInstanceOf(Collection::class, $eager[1]->getRelation('books'));

        $topics = Book::findOrFail(1)->topics;
        self::assertInstanceOf(Collection::class, $topics);
        self::assertSame(['Math', 'OS'], $topics->pluck('label')->all());
        self::assertContainsOnlyInstancesOf(Topic::class, $topics);

        // An unsaved parent and a parent without matches still give a (empty) Collection.
        self::assertInstanceOf(Collection::class, (new Writer())->books);
        self::assertInstanceOf(Collection::class, $eager[1]->getRelation('books'));
        $writer->load('books');
        self::assertInstanceOf(Collection::class, $writer->getRelation('books'));
    }

    #[Test]
    public function toOneRelationsStillGiveAModelOrNull(): void
    {
        $book = Book::findOrFail(1);

        self::assertInstanceOf(Writer::class, $book->writer);
        self::assertNull((new Book())->writer);
    }

    #[Test]
    public function newCollectionIsTheHookForASubclass(): void
    {
        $shelf = ShelvedBook::all();
        self::assertInstanceOf(Shelf::class, $shelf);
        self::assertSame(['Analytical', 'Notes', 'Kernel'], $shelf->titles());

        // Derived collections keep the class; relations and chunks use the hook too.
        self::assertInstanceOf(Shelf::class, $shelf->filter(static fn (ShelvedBook $b): bool => $b->getKey() > 1));
        self::assertInstanceOf(Shelf::class, ShelfWriter::findOrFail(1)->books);
        self::assertInstanceOf(Shelf::class, ShelfWriter::query()->with('books')->first()->getRelation('books'));

        $seen = null;
        ShelvedBook::query()->chunk(10, function (Collection $batch) use (&$seen): bool {
            $seen = $batch;

            return true;
        });
        self::assertInstanceOf(Shelf::class, $seen);
    }

    #[Test]
    public function theBaseModelBuildsThePlainCollection(): void
    {
        self::assertSame(Collection::class, Book::all()::class);
        self::assertSame([], (new Book())->newCollection()->all());
    }

    #[Test]
    public function aCollectionIsImmutableAndNotAnArrayObject(): void
    {
        $collection = Book::all();

        self::assertNotInstanceOf(ArrayObject::class, $collection);
        self::assertSame(['Analytical', 'Notes', 'Kernel'], $collection->map(static fn (Book $b): mixed => $b->title)->all());
        self::assertSame('Analytical', $collection[0]->title);
        self::assertTrue(isset($collection[2]));
        self::assertFalse(isset($collection[3]));

        $before = $collection->count();

        try {
            $collection[] = new Book();
            self::fail('writing to a Collection must throw');
        } catch (LogicException) {
            // expected
        }

        try {
            unset($collection[0]);
            self::fail('unsetting from a Collection must throw');
        } catch (LogicException) {
            // expected
        }

        $collection->filter(static fn (): bool => false);
        self::assertCount($before, $collection);
    }

    #[Test]
    public function aCollectionIsIterableAndCountable(): void
    {
        $titles = [];
        foreach (Book::all() as $key => $book) {
            $titles[$key] = $book->title;
        }

        self::assertSame([0 => 'Analytical', 1 => 'Notes', 2 => 'Kernel'], $titles);
        self::assertTrue(Book::all()->isNotEmpty());
        self::assertTrue(Book::query()->where('id', 0)->get()->isEmpty());
    }
}
