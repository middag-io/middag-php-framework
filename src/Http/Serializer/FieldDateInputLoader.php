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

use DateTimeInterface;
use Middag\Framework\Form\Attribute\Field;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use Symfony\Component\Serializer\Mapping\AttributeMetadata;
use Symfony\Component\Serializer\Mapping\ClassMetadataInterface;
use Symfony\Component\Serializer\Mapping\Loader\LoaderInterface;

/**
 * Marks a date property that carries `#[Field]` as human input.
 *
 * A DTO property declared with `#[Field]` is a form field a person fills in,
 * even when the DTO is mapped by `#[MapRequestPayload]`: the value follows the
 * form rule ({@see IsoDateTimeNormalizer::FORM_INPUT_KEY}), so a date-time
 * without an offset is read in the input time zone instead of being refused.
 * The content type of the request does not choose the rule.
 *
 * The mark goes into the property's denormalization context for every group,
 * after the `#[Context]` the attribute loader read, so a declared
 * `datetime_format` still wins. Only a property whose type is a
 * `DateTimeInterface` is marked: the key never reaches a nested object.
 *
 * @internal
 */
final class FieldDateInputLoader implements LoaderInterface
{
    public function loadClassMetadata(ClassMetadataInterface $classMetadata): bool
    {
        $reflectionClass = $classMetadata->getReflectionClass();
        $loaded = false;

        foreach ($reflectionClass->getProperties() as $property) {
            if ($property->getDeclaringClass()->getName() !== $reflectionClass->getName() || !$this->isHumanDate($property)) {
                continue;
            }

            $attributes = $classMetadata->getAttributesMetadata();

            if (!isset($attributes[$property->getName()])) {
                $classMetadata->addAttributeMetadata(new AttributeMetadata($property->getName()));
                $attributes = $classMetadata->getAttributesMetadata();
            }

            $metadata = $attributes[$property->getName()];
            $contexts = $metadata->getDenormalizationContexts();
            $metadata->setDenormalizationContextForGroups([...$contexts['*'] ?? [], IsoDateTimeNormalizer::FORM_INPUT_KEY => true]);
            $loaded = true;
        }

        return $loaded;
    }

    private function isHumanDate(ReflectionProperty $property): bool
    {
        return $property->getAttributes(Field::class) !== [] && $this->isDateType($property->getType());
    }

    private function isDateType(?ReflectionType $type): bool
    {
        if ($type instanceof ReflectionNamedType) {
            return !$type->isBuiltin() && is_a($type->getName(), DateTimeInterface::class, true);
        }

        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            foreach ($type->getTypes() as $inner) {
                if ($this->isDateType($inner)) {
                    return true;
                }
            }
        }

        return false;
    }
}
