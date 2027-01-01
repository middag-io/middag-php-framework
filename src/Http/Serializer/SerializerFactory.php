<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Serializer;

use Middag\Framework\Http\Inertia\InertiaResponse;
use Middag\Framework\Persistence\CollectionNormalizer;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;
use phpDocumentor\Reflection\DocBlockFactory;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\DecoderInterface;
use Symfony\Component\Serializer\Encoder\EncoderInterface;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorFromClassMetadata;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Mapping\Loader\LoaderChain;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateIntervalNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeZoneNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\JsonSerializableNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\UidNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * Builds the serializer the HTTP layer uses to turn request input into DTOs
 * (`#[MapRequestPayload]`) and objects into Inertia props ({@see InertiaResponse}).
 *
 * It is wired the way a Symfony application wires its `serializer` service:
 *
 * - class metadata is read from the Symfony serializer attributes
 *   (`#[Ignore]`, `#[SerializedName]`, `#[Groups]`, `#[MaxDepth]`,
 *   `#[Context]`, `#[DiscriminatorMap]`) through an {@see AttributeLoader},
 *   then {@see FieldDateInputLoader} marks a `#[Field]` date property as
 *   human input (the form rule of the date input rule);
 * - names go through a {@see MetadataAwareNameConverter}, so a
 *   `#[SerializedName]` wins over the fallback converter;
 * - property types come from PropertyInfo: the PHP docblock first (so a
 *   `list<Item>` property hydrates objects) and reflection next. The docblock
 *   extractor needs `phpdocumentor/reflection-docblock`; without it only
 *   reflection types are read;
 * - the built-in normalizers come in Symfony's priority order: Uid, DateTime,
 *   DateTimeZone, DateInterval, BackedEnum, the persistence {@see CollectionNormalizer}
 *   (before JsonSerializable, which would stop a collection at its first level;
 *   a Model is JsonSerializable, so it normalizes through its `toArray()` with
 *   `$hidden`, `$visible` and loaded relations), JsonSerializable, array, and the
 *   object normalizer last, which takes any object no other normalizer took.
 *
 * @internal
 */
final class SerializerFactory
{
    private static ?ClassMetadataFactoryInterface $metadataFactory = null;

    /**
     * @param null|NameConverterInterface                     $fallbackNameConverter the converter for
     *                                                                               names without a
     *                                                                               `#[SerializedName]`;
     *                                                                               null keeps the
     *                                                                               property names
     * @param list<DecoderInterface|EncoderInterface>         $encoders              the encoders and
     *                                                                               decoders of the
     *                                                                               serializer; none by
     *                                                                               default, which
     *                                                                               suits the objects
     *                                                                               to arrays path
     * @param list<DenormalizerInterface|NormalizerInterface> $normalizers           extra normalizers,
     *                                                                               tried before the
     *                                                                               object normalizer
     * @param null|InputTimeZoneProviderInterface             $inputTimeZone         the time zone a
     *                                                                               calendar date is
     *                                                                               read in; UTC when
     *                                                                               null
     */
    public static function create(?NameConverterInterface $fallbackNameConverter = null, array $encoders = [], array $normalizers = [], ?InputTimeZoneProviderInterface $inputTimeZone = null): Serializer
    {
        $metadataFactory = self::metadataFactory();
        $objects = new ObjectNormalizer(
            classMetadataFactory: $metadataFactory,
            nameConverter: self::nameConverter($fallbackNameConverter),
            propertyTypeExtractor: self::propertyInfo(),
            classDiscriminatorResolver: new ClassDiscriminatorFromClassMetadata($metadataFactory),
        );

        return new Serializer([
            ...$normalizers,
            new UidNormalizer(),
            new IsoDateTimeNormalizer(timeZones: $inputTimeZone),
            new DateTimeZoneNormalizer(),
            new DateIntervalNormalizer(),
            new BackedEnumNormalizer(),
            new CollectionNormalizer(),
            new JsonSerializableNormalizer(),
            new ArrayDenormalizer(),
            new UnknownFieldDenormalizer($objects),
            $objects,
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

    /**
     * The property type extractor of the serializer: docblock types first
     * (when `phpdocumentor/reflection-docblock` is installed), then reflection.
     */
    public static function propertyInfo(): PropertyInfoExtractor
    {
        $reflection = new ReflectionExtractor();
        $typeExtractors = class_exists(DocBlockFactory::class) ? [new PhpDocExtractor(), $reflection] : [$reflection];

        return new PropertyInfoExtractor([$reflection], $typeExtractors, [], [$reflection], [$reflection]);
    }

    private static function metadataFactory(): ClassMetadataFactoryInterface
    {
        return self::$metadataFactory ??= new ClassMetadataFactory(new LoaderChain([new AttributeLoader(), new FieldDateInputLoader()]));
    }
}
