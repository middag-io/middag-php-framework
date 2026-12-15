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

use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\Inertia\InertiaResponse;
use Middag\Framework\Http\Inertia\InertiaVersionManager;
use Middag\Framework\Http\Serializer\ResponseNormalizer;
use Middag\Framework\Http\Serializer\SerializerFactory;
use Middag\Framework\Persistence\Model;
use Middag\Ui\Envelope\Contract\ContractEnvelopeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * FW-013: a Model with date casts gives the same ISO string through
 * jsonResponse(), an Inertia prop and the serializer factory (never the
 * `{date, timezone_type, timezone}` object).
 *
 * @internal
 */
#[CoversClass(ResponseNormalizer::class)]
final class ModelDateSerializationTest extends TestCase
{
    #[Test]
    public function aModelDateIsTheSameStringOnEveryPath(): void
    {
        $model = new class extends Model {
            protected string $table = 'x';

            /** @var array<string, string> */
            protected array $casts = ['at' => 'datetime'];
        };
        $model->setAttribute('at', '2026-03-04 05:06:07');

        $expected = ['at' => '2026-03-04T05:06:07.000000Z'];

        $controller = new class extends AbstractController {
            public function json(mixed $data): JsonResponse
            {
                return $this->jsonResponse($data);
            }
        };
        $viaResponse = json_decode((string) $controller->json($model)->getContent(), true);

        $request = new Request(server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => ContractEnvelopeInterface::VERSION . '.v1']);
        InertiaVersionManager::setVersion('v1');
        $page = json_decode((string) (new InertiaResponse('Page', ['m' => $model], $request))->toResponse()->getContent(), true);

        self::assertSame($expected, $viaResponse);
        self::assertSame($expected, $page['props']['m']);
        self::assertSame($expected, SerializerFactory::create()->normalize($model));
        self::assertSame($expected, ResponseNormalizer::normalize($model));
    }
}
