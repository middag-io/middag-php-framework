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
use Middag\Framework\Http\Serializer\RequestSerializerDefinitions;
use Middag\Framework\Http\Serializer\SerializerFactory;
use Middag\Framework\Tests\Http\Serializer\Fixture\Item;
use Middag\Framework\Tests\Http\Serializer\Fixture\Order;
use phpDocumentor\Reflection\DocBlockFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\UnsupportedFormatException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * FW-019: `create()` takes encoders; the request serializer decodes JSON and
 * refuses XML with 415; the Inertia serializer has none.
 *
 * @internal
 */
#[CoversClass(SerializerFactory::class)]
#[CoversClass(RequestSerializerDefinitions::class)]
final class SerializerFactoryTest extends TestCase
{
    #[Test]
    public function createTakesEncodersAndTheInertiaSerializerHasNone(): void
    {
        $json = '{"qty":2,"sku":"A"}';

        self::assertEquals(new Item(2, 'A'), SerializerFactory::create(null, [new JsonEncoder()])->deserialize($json, Item::class, 'json'));

        $this->expectException(UnsupportedFormatException::class);
        SerializerFactory::create()->deserialize($json, Item::class, 'json');
    }

    #[Test]
    public function theRequestSerializerDecodesJsonAndRefusesXmlWith415(): void
    {
        $resolver = new RequestPayloadValueResolver(
            RequestSerializerDefinitions::createSerializer(),
            RequestSerializerDefinitions::createValidator(),
        );
        $argument = new ArgumentMetadata('item', Item::class, false, false, null, false, [new MapRequestPayload()]);
        $map = static function (Request $request) use ($resolver, $argument): mixed {
            $kernel = self::createStub(HttpKernelInterface::class);
            $event = new ControllerArgumentsEvent($kernel, static fn (Item $item): Item => $item, $resolver->resolve($request, $argument), $request, HttpKernelInterface::MAIN_REQUEST);
            $resolver->onKernelControllerArguments($event);

            return $event->getArguments()[0];
        };

        $json = new Request(server: ['CONTENT_TYPE' => 'application/json'], content: '{"qty":3,"sku":"B"}');
        self::assertEquals(new Item(3, 'B'), $map($json));

        $this->expectException(UnsupportedMediaTypeHttpException::class);
        $map(new Request(server: ['CONTENT_TYPE' => 'application/xml'], content: '<r/>'));
    }

    #[Test]
    public function normalizersRegisteredByTheCallerRunBeforeTheObjectNormalizer(): void
    {
        $collection = new class implements DenormalizerInterface, NormalizerInterface {
            public function normalize(mixed $data, ?string $format = null, array $context = []): array
            {
                return ['custom' => true];
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                return $data instanceof Item;
            }

            public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
            {
                return new Item(99);
            }

            public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
            {
                return Item::class === $type;
            }

            public function getSupportedTypes(?string $format): array
            {
                return [Item::class => true];
            }
        };

        $serializer = SerializerFactory::create(null, [], [$collection]);

        self::assertSame(['custom' => true], $serializer->normalize(new Item(1)));
        self::assertEquals(new Item(99), $serializer->denormalize([], Item::class));
    }

    #[Test]
    public function aListOfItemsHydratesObjects(): void
    {
        if (!class_exists(DocBlockFactory::class)) {
            self::markTestSkipped('phpdocumentor/reflection-docblock is not installed.');
        }

        $order = SerializerFactory::create()->denormalize([
            'placedAt' => '2026-12-24T10:00:00+00:00',
            'reference' => '0192f0a4-7c1e-7d3a-9b1e-2f3c4d5e6f70',
            'items' => [['qty' => 1, 'sku' => 'A'], ['qty' => 2, 'sku' => 'B']],
        ], Order::class);

        self::assertEquals(new DateTimeImmutable('2026-12-24T10:00:00', new DateTimeZone('UTC')), $order->placedAt);
        self::assertEquals(Uuid::fromString('0192f0a4-7c1e-7d3a-9b1e-2f3c4d5e6f70'), $order->reference);
        self::assertEquals([new Item(1, 'A'), new Item(2, 'B')], $order->items);
    }

    #[Test]
    public function aHydrationErrorSaysTheExpectedType(): void
    {
        try {
            SerializerFactory::create()->denormalize(['qty' => 'many', 'sku' => 'A'], Item::class, null, ['disable_type_enforcement' => false]);
            self::fail('A string for an int must be refused.');
        } catch (NotNormalizableValueException $notNormalizableValueException) {
            self::assertSame(['int'], $notNormalizableValueException->getExpectedTypes());
            self::assertStringContainsString('int', $notNormalizableValueException->getMessage());
            self::assertSame('qty', $notNormalizableValueException->getPath());
        }
    }
}
