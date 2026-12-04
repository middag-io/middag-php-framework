<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Serializer;

use Middag\Framework\Http\Inertia\InertiaResponse;
use Middag\Framework\Http\Request\DtoHydrator;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Encoder\DecoderInterface;
use Symfony\Component\Serializer\Encoder\EncoderInterface;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorFromClassMetadata;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateIntervalNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeZoneNormalizer;
use Symfony\Component\Serializer\Normalizer\JsonSerializableNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\UidNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * Builds the serializer the HTTP layer uses to turn request input into DTOs
 * ({@see DtoHydrator}) and objects into Inertia props ({@see InertiaResponse}).
 *
 * It is wired the way a Symfony application wires its `serializer` service:
 *
 * - class metadata is read from the Symfony serializer attributes
 *   (`#[Ignore]`, `#[SerializedName]`, `#[Groups]`, `#[MaxDepth]`,
 *   `#[Context]`, `#[DiscriminatorMap]`) through an {@see AttributeLoader};
 * - names go through a {@see MetadataAwareNameConverter}, so a
 *   `#[SerializedName]` wins over the fallback converter;
 * - the built-in normalizers come in Symfony's priority order: Uid, DateTime,
 *   DateTimeZone, DateInterval, BackedEnum, JsonSerializable, array, and the
 *   object normalizer last, which takes any object no other normalizer took.
 *
 * @internal
 */
final class SerializerFactory
{
    private static ?ClassMetadataFactoryInterface $metadataFactory = null;

    /**
     * @param null|NameConverterInterface             $fallbackNameConverter the converter for
     *                                                                       names without a
     *                                                                       `#[SerializedName]`;
     *                                                                       null keeps the
     *                                                                       property names
     * @param list<DecoderInterface|EncoderInterface> $encoders              the encoders and
     *                                                                       decoders of the
     *                                                                       serializer; none by
     *                                                                       default, which
     *                                                                       suits the objects
     *                                                                       to arrays path
     */
    public static function create(?NameConverterInterface $fallbackNameConverter = null, array $encoders = []): Serializer
    {
        $metadataFactory = self::metadataFactory();

        return new Serializer([
            new UidNormalizer(),
            new DateTimeNormalizer(),
            new DateTimeZoneNormalizer(),
            new DateIntervalNormalizer(),
            new BackedEnumNormalizer(),
            new JsonSerializableNormalizer(),
            new ArrayDenormalizer(),
            new ObjectNormalizer(
                classMetadataFactory: $metadataFactory,
                nameConverter: self::nameConverter($fallbackNameConverter),
                propertyTypeExtractor: new ReflectionExtractor(),
                classDiscriminatorResolver: new ClassDiscriminatorFromClassMetadata($metadataFactory),
            ),
        ], $encoders);
    }

    /**
     * The name converter {@see self::create()} wires: the serializer attribute
     * metadata first, then `$fallbackNameConverter`.
     */
    public static function nameConverter(?NameConverterInterface $fallbackNameConverter = null): MetadataAwareNameConverter
    {
        return new MetadataAwareNameConverter(self::metadataFactory(), $fallbackNameConverter);
    }

    private static function metadataFactory(): ClassMetadataFactoryInterface
    {
        return self::$metadataFactory ??= new ClassMetadataFactory(new AttributeLoader());
    }
}
