<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Response;

use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\Inertia\InertiaResponse;
use Middag\Framework\Http\Inertia\InertiaVersionManager;
use Middag\Framework\Http\Serializer\ResponseNormalizer;
use Middag\Framework\Http\Serializer\SerializerFactory;
use Middag\Framework\Persistence\CollectionNormalizer;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Persistence\Fixture\SerialWriter;
use Middag\Ui\Envelope\Contract\ContractEnvelopeInterface;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Serializer\Normalizer\JsonSerializableNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * A Model with a loaded to-many relation serializes the same through
 * `toArray()`, `json_encode()`, `jsonResponse()`, an Inertia prop and the
 * serializer factory: `$hidden` applies to each nested item and an unloaded
 * relation is absent.
 *
 * @internal
 */
#[CoversClass(ResponseNormalizer::class)]
#[CoversClass(SerializerFactory::class)]
final class ModelRelationJsonResponseTest extends TestCase
{
    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE writers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, secret TEXT)');
        $pdo->exec('CREATE TABLE books (id INTEGER PRIMARY KEY AUTOINCREMENT, writer_id INTEGER, title TEXT, isbn TEXT)');
        $pdo->exec("INSERT INTO writers (name, secret) VALUES ('Ada', 's3cret')");
        $pdo->exec("INSERT INTO books (writer_id, title, isbn) VALUES (1, 'Analytical', 'isbn-1'), (1, 'Notes', 'isbn-2')");

        Model::setConnection(new PdoConnectionAdapter($pdo));
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
        ResponseNormalizer::use(null);
    }

    #[Test]
    public function aLoadedToManyRelationSerializesTheSameOnEveryPath(): void
    {
        $writer = SerialWriter::query()->with('books')->get()->first();
        $expected = [
            'id' => 1,
            'name' => 'Ada',
            'books' => [
                ['id' => 1, 'writer_id' => 1, 'title' => 'Analytical'],
                ['id' => 2, 'writer_id' => 1, 'title' => 'Notes'],
            ],
        ];

        self::assertSame($expected, $writer->toArray());
        self::assertSame($expected, json_decode((string) json_encode($writer), true));
        self::assertSame($expected, $this->viaJsonResponse($writer));
        self::assertSame($expected, $this->viaInertiaProp($writer));
        self::assertSame($expected, SerializerFactory::create()->normalize($writer));
    }

    #[Test]
    public function aCollectionOfModelsSerializesTheSameOnEveryPath(): void
    {
        $writers = SerialWriter::query()->with('books')->get();
        $expected = json_decode((string) json_encode($writers), true);

        self::assertCount(2, $expected[0]['books']);
        self::assertArrayNotHasKey('isbn', $expected[0]['books'][0]);
        self::assertArrayNotHasKey('secret', $expected[0]);
        self::assertSame($expected, $this->viaJsonResponse($writers));
        self::assertSame($expected, $this->viaInertiaProp($writers));
        self::assertSame($expected, SerializerFactory::create()->normalize($writers));
    }

    #[Test]
    public function anUnloadedRelationIsAbsent(): void
    {
        $writer = SerialWriter::query()->get()->first();
        $expected = ['id' => 1, 'name' => 'Ada'];

        self::assertSame($expected, $writer->toArray());
        self::assertSame($expected, $this->viaJsonResponse($writer));
        self::assertSame($expected, $this->viaInertiaProp($writer));
        self::assertSame($expected, SerializerFactory::create()->normalize($writer));
    }

    #[Test]
    public function theSingleFactoryRegistersTheCollectionNormalizerBeforeJsonSerializable(): void
    {
        $property = new ReflectionProperty(Serializer::class, 'normalizers');
        $classes = array_map(static fn (object $n): string => $n::class, $property->getValue(SerializerFactory::create()));

        self::assertContains(CollectionNormalizer::class, $classes);
        self::assertLessThan(array_search(JsonSerializableNormalizer::class, $classes, true), array_search(CollectionNormalizer::class, $classes, true));
    }

    private function viaJsonResponse(mixed $data): mixed
    {
        $controller = new class extends AbstractController {
            public function json(mixed $data): JsonResponse
            {
                return $this->jsonResponse($data);
            }
        };

        return json_decode((string) $controller->json($data)->getContent(), true);
    }

    private function viaInertiaProp(mixed $data): mixed
    {
        $request = new Request(server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => ContractEnvelopeInterface::VERSION . '.v1']);
        InertiaVersionManager::setVersion('v1');
        $page = json_decode((string) (new InertiaResponse('Page', ['value' => $data], $request))->toResponse()->getContent(), true);

        return $page['props']['value'];
    }
}
