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

use JsonSerializable;
use stdClass;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * Turns a value that leaves the application (a JSON response body, an Inertia
 * prop) into scalars and arrays, through the one serializer of
 * {@see SerializerFactory}. A DTO with a date, a Uid or a `list<Item>` property
 * is written the same way on both paths.
 *
 * The serializer has no encoder and keeps the property names. A host adds a
 * normalizer (for example a persistence Collection normalizer) by building its
 * own serializer and calling {@see self::use()}.
 *
 * @internal
 */
final class ResponseNormalizer
{
    private static ?Serializer $serializer = null;

    public static function normalize(mixed $value): mixed
    {
        if (null === $value || is_scalar($value)) {
            return $value;
        }

        if (is_array($value)) {
            return array_map(self::normalize(...), $value);
        }

        if ($value instanceof JsonSerializable) {
            return $value->jsonSerialize();
        }

        // A stdClass is how a value object marks a JSON object, `{}` when
        // empty. The object normalizer would turn it into an array, and an
        // empty array encodes as `[]`, so keep it an object.
        if ($value instanceof stdClass) {
            return (object) array_map(self::normalize(...), get_object_vars($value));
        }

        if (is_object($value)) {
            return (self::$serializer ??= SerializerFactory::create())->normalize($value, null, [
                AbstractNormalizer::CIRCULAR_REFERENCE_HANDLER => static fn (object $o): string => $o::class,
                AbstractObjectNormalizer::SKIP_NULL_VALUES => false,
                AbstractObjectNormalizer::ENABLE_MAX_DEPTH => true,
            ]);
        }

        return $value;
    }

    /**
     * Replace the serializer used for responses and props; null restores the
     * default one.
     */
    public static function use(?Serializer $serializer): void
    {
        self::$serializer = $serializer;
    }
}
