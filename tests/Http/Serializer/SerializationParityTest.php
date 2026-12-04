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
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\Inertia\InertiaResponse;
use Middag\Framework\Http\Inertia\InertiaVersionManager;
use Middag\Framework\Http\Serializer\ResponseNormalizer;
use Middag\Framework\Tests\Http\Serializer\Fixture\Item;
use Middag\Framework\Tests\Http\Serializer\Fixture\Order;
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

        $request = new Request(server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => 'v1']);
        InertiaVersionManager::setVersion('v1');
        $page = json_decode((string) (new InertiaResponse('Page', ['order' => $order], $request))->toResponse()->getContent(), true);
        $viaProp = $page['props']['order'];

        self::assertSame($expected, $viaResponse);
        self::assertSame($expected, $viaProp);
    }
}
