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
use Middag\Framework\Persistence\CollectionNormalizer;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Persistence\Fixture\SerialWriter;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\JsonSerializableNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * The normalizer the integrator registers in the serializer factory: a
 * Collection normalizes to what `json_encode()` shows, nested relations and
 * `$hidden` included.
 *
 * @internal
 */
#[CoversClass(CollectionNormalizer::class)]
final class CollectionNormalizerTest extends TestCase
{
    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE writers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, secret TEXT)');
        $pdo->exec('CREATE TABLE books (id INTEGER PRIMARY KEY AUTOINCREMENT, writer_id INTEGER, title TEXT, isbn TEXT)');
        $pdo->exec("INSERT INTO writers (name, secret) VALUES ('Ada', 's3cret')");
        $pdo->exec("INSERT INTO books (writer_id, title, isbn) VALUES (1, 'Analytical', 'isbn-1')");

        Model::setConnection(new PdoConnectionAdapter($pdo));
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function aCollectionNormalizesToItsJsonForm(): void
    {
        $serializer = new Serializer([new CollectionNormalizer(), new JsonSerializableNormalizer()], [new JsonEncoder()]);
        $writers = SerialWriter::query()->with('books')->get();

        $normalized = $serializer->normalize($writers, 'json');

        self::assertSame(json_decode((string) json_encode($writers), true), $normalized);
        self::assertSame([['id' => 1, 'name' => 'Ada', 'books' => [['id' => 1, 'writer_id' => 1, 'title' => 'Analytical']]]], $normalized);
        self::assertSame($normalized, json_decode($serializer->serialize($writers, 'json'), true));
    }

    #[Test]
    public function itSupportsOnlyCollections(): void
    {
        $normalizer = new CollectionNormalizer();

        self::assertTrue($normalizer->supportsNormalization(new Collection()));
        self::assertFalse($normalizer->supportsNormalization([1]));
        self::assertFalse($normalizer->supportsNormalization(new stdClass()));
        self::assertSame([Collection::class => true], $normalizer->getSupportedTypes('json'));
    }
}
