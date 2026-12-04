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

use Middag\Framework\Http\Serializer\RequestSerializerDefinitions;
use Middag\Framework\Http\Serializer\SerializerFactory;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\PayloadDto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\UnsupportedFormatException;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;

/**
 * @internal
 */
#[CoversClass(SerializerFactory::class)]
#[CoversClass(RequestSerializerDefinitions::class)]
final class SerializerFactoryEncodersTest extends TestCase
{
    #[Test]
    public function createWithNoEncodersBuildsASerializerThatCannotDecodeJson(): void
    {
        $serializer = SerializerFactory::create();

        $this->expectException(UnsupportedFormatException::class);

        $serializer->deserialize('{"price":1}', PayloadDto::class, 'json');
    }

    #[Test]
    public function createWithAJsonEncoderDecodesJson(): void
    {
        $serializer = SerializerFactory::create(new CamelCaseToSnakeCaseNameConverter(), [new JsonEncoder()]);

        self::assertEquals(new PayloadDto(1, 'A'), $serializer->deserialize('{"price":1,"full_name":"A"}', PayloadDto::class, 'json'));
    }

    #[Test]
    public function theRequestSerializerDecodesJsonAndRefusesXml(): void
    {
        $serializer = RequestSerializerDefinitions::createSerializer();

        self::assertEquals(new PayloadDto(1, 'A'), $serializer->deserialize('{"price":1,"full_name":"A"}', PayloadDto::class, 'json'));

        $this->expectException(UnsupportedFormatException::class);
        $serializer->deserialize('<r/>', PayloadDto::class, 'xml');
    }

    #[Test]
    public function theInertiaSerializerKeepsPropertyNamesAndHasNoEncoder(): void
    {
        $serializer = SerializerFactory::create();

        self::assertSame(['price' => 1, 'fullName' => 'A'], $serializer->normalize(new PayloadDto(1, 'A')));
    }
}
