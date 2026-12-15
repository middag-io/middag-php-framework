<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Serializer;

use DateTimeImmutable;
use DateTimeZone;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\Inertia\InertiaResponse;
use Middag\Framework\Http\Inertia\InertiaVersionManager;
use Middag\Framework\Http\Serializer\ResponseNormalizer;
use Middag\Framework\Http\Serializer\SerializerFactory;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Http\Serializer\Fixture\Item;
use Middag\Framework\Tests\Http\Serializer\Fixture\Order;
use Middag\Framework\Tests\Persistence\Fixture\SerialWriter;
use Middag\Ui\Envelope\Contract\ContractEnvelopeInterface;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * A DTO with a date, a Uid and a `list<Item>` property is written the same
 * way by `jsonResponse()` and as an Inertia prop.
 *
 * @internal
 */
#[CoversClass(ResponseNormalizer::class)]
#[CoversClass(AbstractController::class)]
final class SerializationParityTest extends TestCase
{
    protected function tearDown(): void
    {
        ResponseNormalizer::use(null);
    }

    #[Test]
    public function jsonResponseAndAnInertiaPropSerializeTheSame(): void
    {
        $order = new Order(
            new DateTimeImmutable('2026-12-24T10:00:00', new DateTimeZone('UTC')),
            Uuid::fromString('0192f0a4-7c1e-7d3a-9b1e-2f3c4d5e6f70'),
            [new Item(1, 'A'), new Item(2, 'B')],
        );
        $expected = [
            'placedAt' => '2026-12-24T10:00:00+00:00',
            'reference' => '0192f0a4-7c1e-7d3a-9b1e-2f3c4d5e6f70',
            'items' => [['qty' => 1, 'sku' => 'A'], ['qty' => 2, 'sku' => 'B']],
        ];

        $controller = new class extends AbstractController {
            public function json(mixed $data): JsonResponse
            {
                return $this->jsonResponse($data);
            }
        };
        $viaResponse = json_decode((string) $controller->json($order)->getContent(), true);

        $request = new Request(server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => ContractEnvelopeInterface::VERSION . '.v1']);
        InertiaVersionManager::setVersion('v1');
        $page = json_decode((string) (new InertiaResponse('Page', ['order' => $order], $request))->toResponse()->getContent(), true);
        $viaProp = $page['props']['order'];

        self::assertSame($expected, $viaResponse);
        self::assertSame($expected, $viaProp);
    }

    #[Test]
    public function aCollectionOfModelsSerializesTheSameOnBothPathsAndThroughTheFactory(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE writers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, secret TEXT)');
        $pdo->exec('CREATE TABLE books (id INTEGER PRIMARY KEY AUTOINCREMENT, writer_id INTEGER, title TEXT, isbn TEXT)');
        $pdo->exec("INSERT INTO writers (name, secret) VALUES ('Ada', 's3cret')");
        $pdo->exec("INSERT INTO books (writer_id, title, isbn) VALUES (1, 'Analytical', 'isbn-1')");
        Model::setConnection(new PdoConnectionAdapter($pdo));

        try {
            $writers = SerialWriter::query()->with('books')->get();
        } finally {
            Model::resetSlot();
        }

        $expected = [['id' => 1, 'name' => 'Ada', 'books' => [['id' => 1, 'writer_id' => 1, 'title' => 'Analytical']]]];

        $controller = new class extends AbstractController {
            public function json(mixed $data): JsonResponse
            {
                return $this->jsonResponse($data);
            }
        };
        $request = new Request(server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => ContractEnvelopeInterface::VERSION . '.v1']);
        InertiaVersionManager::setVersion('v1');
        $page = json_decode((string) (new InertiaResponse('Page', ['writers' => $writers], $request))->toResponse()->getContent(), true);

        self::assertSame($expected, json_decode((string) $controller->json($writers)->getContent(), true));
        self::assertSame($expected, $page['props']['writers']);
        self::assertSame($expected, SerializerFactory::create()->normalize($writers));
    }
}
