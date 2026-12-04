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
use Middag\Framework\Tests\Persistence\Fixture\SerialBook;
use Middag\Framework\Tests\Persistence\Fixture\SerialWriter;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Loaded relations in toArray() and JSON (FW-013): a to-many relation is the
 * same in `toArray()` and `json_encode()`, `$hidden` and `$visible` hold per
 * item and for relation names, an unloaded relation is absent, and a cycle
 * between parent and children ends. The `jsonResponse()` and Inertia part is
 * the integrator's.
 *
 * @internal
 */
#[CoversClass(Model::class)]
#[CoversClass(Collection::class)]
final class ModelRelationSerializationTest extends TestCase
{
    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE writers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, secret TEXT)');
        $pdo->exec('CREATE TABLE books (id INTEGER PRIMARY KEY AUTOINCREMENT, writer_id INTEGER, title TEXT, isbn TEXT)');
        $pdo->exec("INSERT INTO writers (name, secret) VALUES ('Ada', 's3cret'), ('Linus', 'hush')");
        $pdo->exec("INSERT INTO books (writer_id, title, isbn) VALUES (1, 'Analytical', 'isbn-1'), (1, 'Notes', 'isbn-2'), (2, 'Kernel', 'isbn-3')");

        Model::setConnection(new PdoConnectionAdapter($pdo));
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function aLoadedToManyRelationIsTheSameInToArrayAndJson(): void
    {
        $writer = SerialWriter::findOrFail(1)->load('books');

        $array = $writer->toArray();
        self::assertSame(
            ['id' => 1, 'name' => 'Ada', 'books' => [
                ['id' => 1, 'writer_id' => 1, 'title' => 'Analytical'],
                ['id' => 2, 'writer_id' => 1, 'title' => 'Notes'],
            ]],
            $array,
        );
        self::assertSame(json_encode($array), json_encode($writer));
        self::assertSame($array, json_decode((string) json_encode($writer), true));
    }

    #[Test]
    public function hiddenHoldsPerItemOfTheRelationAndForTheRelationName(): void
    {
        $writer = SerialWriter::findOrFail(1)->load('books', 'audit');
        $json = (string) json_encode($writer);

        self::assertStringNotContainsString('isbn', $json);
        self::assertStringNotContainsString('s3cret', $json);
        self::assertArrayNotHasKey('audit', $writer->toArray(), 'a hidden relation name is left out');
        self::assertSame('isbn-1', $writer->books[0]->getAttribute('isbn'), 'still readable and persisted');
    }

    #[Test]
    public function anUnloadedRelationDoesNotAppearAndSerializingDoesNotLoadIt(): void
    {
        $writer = SerialWriter::findOrFail(1);

        self::assertArrayNotHasKey('books', $writer->toArray());
        self::assertFalse($writer->relationLoaded('books'));
        self::assertStringNotContainsString('books', (string) json_encode($writer));
    }

    #[Test]
    public function aLoadedButEmptyToManyRelationIsAnEmptyList(): void
    {
        $writer = SerialWriter::findOrFail(1);
        $writer->setRelation('books', new Collection());

        self::assertSame([], $writer->toArray()['books']);
        self::assertStringContainsString('"books":[]', (string) json_encode($writer));
    }

    #[Test]
    public function aLoadedToOneRelationSerializesAsAModelOrNull(): void
    {
        $book = SerialBook::findOrFail(3)->load('writer');

        self::assertSame(
            ['id' => 3, 'writer_id' => 2, 'title' => 'Kernel', 'writer' => ['id' => 2, 'name' => 'Linus']],
            $book->toArray(),
        );

        $book->setRelation('writer', null);
        self::assertNull($book->toArray()['writer']);
    }

    #[Test]
    public function aCycleBetweenParentAndChildrenEnds(): void
    {
        $writer = SerialWriter::findOrFail(1)->load('books');
        foreach ($writer->books as $book) {
            $book->setRelation('writer', $writer);
        }

        $array = $writer->toArray();

        // The parent, met again inside its own serialization, gives its attributes only.
        self::assertSame(['id' => 1, 'name' => 'Ada'], $array['books'][0]['writer']);
        self::assertSame($array, json_decode((string) json_encode($writer), true));

        // The guard is released afterwards: a second call gives the same result.
        self::assertSame($array, $writer->toArray());
    }

    #[Test]
    public function aVisibleAllowlistFiltersAttributesAndRelations(): void
    {
        $book = new class extends Model {
            protected string $table = 'books';

            /** @var list<string> */
            protected array $visible = ['id', 'title', 'writer'];

            /** @var list<string> */
            protected array $hidden = ['title'];
        };
        $book->setAttribute('id', 1);
        $book->setAttribute('title', 'T');
        $book->setAttribute('isbn', 'x');
        $book->setRelation('writer', SerialWriter::findOrFail(1));
        $book->setRelation('other', SerialWriter::findOrFail(2));

        // visible keeps id, title and writer; hidden then removes title.
        self::assertSame(['id' => 1, 'writer' => ['id' => 1, 'name' => 'Ada']], $book->toArray());
        self::assertSame(['id', 'title', 'writer'], $book->getVisible());
    }

    #[Test]
    public function aCollectionOfModelsSerializesWithHiddenHonoured(): void
    {
        $writers = SerialWriter::query()->orderBy('id')->with('books')->get();

        self::assertSame($writers->toArray(), json_decode((string) json_encode($writers), true));
        self::assertStringNotContainsString('secret', (string) json_encode($writers));
        self::assertStringNotContainsString('isbn', (string) json_encode($writers));
        self::assertCount(2, $writers->toArray()[0]['books']);
        self::assertCount(1, $writers->toArray()[1]['books']);
    }
}
