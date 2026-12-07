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
use Middag\Framework\Persistence\Relation\BelongsTo;
use Middag\Framework\Persistence\Relation\BelongsToMany;
use Middag\Framework\Persistence\Relation\HasMany;
use Middag\Framework\Persistence\Relation\HasOne;
use Middag\Framework\Persistence\Relation\Relation;
use Middag\Framework\Tests\Persistence\Fixture\Bio;
use Middag\Framework\Tests\Persistence\Fixture\Book;
use Middag\Framework\Tests\Persistence\Fixture\Topic;
use Middag\Framework\Tests\Persistence\Fixture\Writer;
use Middag\Framework\Tests\Tooling\ProvesMethod;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * One test per public method of {@see Relation} and its four implementations,
 * against Laravel's `Eloquent\Relations` (FW-013). Rows: writers Ada(1) and
 * Linus(2); books 1,2 of Ada and 3 of Linus; one bio of Ada; topics Math(1)
 * and OS(2); pivot (book,topic) = (1,1) (1,2) (3,2).
 *
 * @internal
 */
#[CoversClass(Relation::class)]
#[CoversClass(HasOne::class)]
#[CoversClass(HasMany::class)]
#[CoversClass(BelongsTo::class)]
#[CoversClass(BelongsToMany::class)]
final class RelationContractTest extends TestCase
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

        Model::resetSlot();
        Model::setConnection(new PdoConnectionAdapter($pdo));
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    #[ProvesMethod(Relation::class, '__construct')]
    #[ProvesMethod(Relation::class, 'getQuery')]
    #[ProvesMethod(HasMany::class, '__construct')]
    public function aRelationQueryIsAFreshCopyOfTheQueryItWasBuiltWithConstrainedToItsParent(): void
    {
        $query = (new Book())->newQuery();
        $relation = new HasMany($query, Writer::findOrFail(1), 'writer_id', 'id');

        $constrained = $relation->getQuery();
        self::assertNotSame($query, $constrained, 'the query the relation was built with stays unconstrained for eager loading');
        self::assertNotSame($constrained, $relation->getQuery(), 'each call is a fresh query');
        self::assertSame([1, 2], $this->keys($constrained->get()->all()));
        self::assertSame([1, 2, 3], $this->keys($query->get()->all()));
        self::assertInstanceOf(ModelQuery::class, (new Writer())->books()->getQuery());
    }

    #[Test]
    #[ProvesMethod(Relation::class, 'getEager')]
    public function getEagerRunsTheConstrainedQuery(): void
    {
        $writers = [Writer::findOrFail(1), Writer::findOrFail(2)];
        $relation = (new Writer())->books();
        $relation->addEagerConstraints($writers);

        $eager = $relation->getEager();

        self::assertSame([1, 2, 3], $this->keys($eager));
        self::assertContainsOnlyInstancesOf(Book::class, $eager);
    }

    #[Test]
    #[ProvesMethod(HasMany::class, 'getResults')]
    #[ProvesMethod(HasMany::class, 'addEagerConstraints')]
    #[ProvesMethod(HasMany::class, 'match')]
    #[ProvesMethod(Relation::class, 'getResults')]
    #[ProvesMethod(Relation::class, 'addEagerConstraints')]
    #[ProvesMethod(Relation::class, 'match')]
    public function hasManyResolvesLazyAndMatchesEager(): void
    {
        $results = Writer::findOrFail(1)->books()->getResults();
        self::assertInstanceOf(Collection::class, $results);
        self::assertSame([1, 2], $this->keys($results));

        $writers = [Writer::findOrFail(1), Writer::findOrFail(2)];
        $relation = (new Writer())->books();
        $relation->addEagerConstraints([$writers[0]]);

        $matched = $relation->match($writers, $relation->getEager(), 'books');

        self::assertSame([1, 2], $this->keys($matched[0]->getRelation('books')));
        self::assertCount(0, $matched[1]->getRelation('books'), 'a parent without children gets an empty collection');
    }

    #[Test]
    #[ProvesMethod(HasOne::class, '__construct')]
    #[ProvesMethod(HasOne::class, 'getResults')]
    #[ProvesMethod(HasOne::class, 'addEagerConstraints')]
    #[ProvesMethod(HasOne::class, 'match')]
    public function hasOneResolvesLazyAndMatchesEager(): void
    {
        $relation = new HasOne((new Bio())->newQuery(), Writer::findOrFail(1), 'writer_id', 'id');
        self::assertInstanceOf(Bio::class, $relation->getResults());
        self::assertNull(Writer::findOrFail(2)->bio()->getResults());

        $writers = [Writer::findOrFail(1), Writer::findOrFail(2)];
        $eager = (new Writer())->bio();
        $eager->addEagerConstraints($writers);

        $matched = $eager->match($writers, $eager->getEager(), 'bio');

        self::assertInstanceOf(Bio::class, $matched[0]->getRelation('bio'));
        self::assertNull($matched[1]->getRelation('bio'));
    }

    #[Test]
    #[ProvesMethod(BelongsTo::class, '__construct')]
    #[ProvesMethod(BelongsTo::class, 'getResults')]
    #[ProvesMethod(BelongsTo::class, 'addEagerConstraints')]
    #[ProvesMethod(BelongsTo::class, 'match')]
    public function belongsToResolvesLazyAndMatchesEager(): void
    {
        $relation = new BelongsTo((new Writer())->newQuery(), Book::findOrFail(3), 'writer_id', 'id');
        self::assertSame('Linus', $relation->getResults()?->getAttribute('name'));

        $books = [Book::findOrFail(1), Book::findOrFail(3)];
        $eager = (new Book())->writer();
        $eager->addEagerConstraints($books);

        $matched = $eager->match($books, $eager->getEager(), 'writer');

        self::assertSame('Ada', $matched[0]->getRelation('writer')->getAttribute('name'));
        self::assertSame('Linus', $matched[1]->getRelation('writer')->getAttribute('name'));
    }

    #[Test]
    #[ProvesMethod(BelongsToMany::class, '__construct')]
    #[ProvesMethod(BelongsToMany::class, 'getResults')]
    #[ProvesMethod(BelongsToMany::class, 'addEagerConstraints')]
    #[ProvesMethod(BelongsToMany::class, 'match')]
    public function belongsToManyResolvesThroughThePivotAndMatchesEager(): void
    {
        $relation = new BelongsToMany((new Topic())->newQuery(), Book::findOrFail(1), 'book_topic', 'book_id', 'topic_id', 'id', 'id');
        $results = $relation->getResults();
        self::assertInstanceOf(Collection::class, $results);
        self::assertSame([1, 2], $this->keys($results));

        $books = [Book::findOrFail(1), Book::findOrFail(2), Book::findOrFail(3)];
        $eager = (new Book())->topics();
        $eager->addEagerConstraints($books);

        $matched = $eager->match($books, $eager->getEager(), 'topics');

        self::assertSame([1, 2], $this->keys($matched[0]->getRelation('topics')));
        self::assertCount(0, $matched[1]->getRelation('topics'));
        self::assertSame([2], $this->keys($matched[2]->getRelation('topics')));
    }

    /**
     * @return array<int, int|string>
     */
    private function keys(iterable $models, string $key = 'id'): array
    {
        $out = [];
        foreach ($models as $model) {
            $out[] = $model->getAttribute($key);
        }
        sort($out);

        return $out;
    }
}
