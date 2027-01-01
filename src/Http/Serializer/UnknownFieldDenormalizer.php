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

use Middag\Framework\Http\EventListener\ValidationFailedListener;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;

/**
 * Collects the fields that an object does not have, for a request that refuses
 * them (`allow_extra_attributes: false`), beside the values of the wrong type.
 *
 * The first of them stops the reading with an {@see ExtraAttributesException},
 * which nothing turns into an answer about the request. symfony/serializer 8.1
 * can collect them, and its payload resolver does not ask for it; who does, in
 * the context, gets Symfony's collection. {@see ValidationFailedListener} gives
 * both the same text.
 *
 * @internal
 */
final readonly class UnknownFieldDenormalizer implements DenormalizerInterface
{
    public const string MESSAGE = 'This field was not expected.';

    /** Where the serializer keeps the values of the wrong type while it reads. */
    private const string COLLECTED = 'not_normalizable_value_exceptions';

    /** Says that the objects inside the one being read may have any field. */
    private const string ONLY_THE_OUTER = '_middag_unknown_fields_of_the_outer';

    public function __construct(private ObjectNormalizer $objects) {}

    /**
     * @param array<string, mixed> $context
     */
    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return ($context[AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES] ?? true) === false
            && (isset($context[self::COLLECTED]) || ($context[DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS] ?? false) === true)
            && !isset($context['extra_attributes_exceptions']) && ($context['collect_extra_attributes_errors'] ?? false) !== true
            && $this->objects->supportsDenormalization($data, $type, $format, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
    {
        $lenient = [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => true] + $context;

        if (isset($context[self::ONLY_THE_OUTER])) {
            return $this->objects->denormalize($data, $type, $format, $lenient);
        }

        /** @var list<NotNormalizableValueException> $collected */
        $collected = &$context[self::COLLECTED];
        $before = $collected;
        $unknown = [];

        // The second reading leaves out what an object inside this one said by an exception.
        foreach ([$context, [self::ONLY_THE_OUTER => true] + $context] as $reading) {
            try {
                $object = $this->objects->denormalize($data, $type, $format, $reading);
                array_push($collected, ...$unknown);

                return $object;
            } catch (ExtraAttributesException $extraAttributesException) {
                // The other objects inside this one already said theirs.
                $said = array_filter(\array_slice($collected, \count($before)), static fn (NotNormalizableValueException $error): bool => $error->getMessage() === self::MESSAGE);
                $unknown = [...$unknown, ...$said, ...$this->errorsOf($extraAttributesException, $context)];
                $collected = $before;
            }

            if (!$extraAttributesException->getPrevious() instanceof ExtraAttributesException) {
                break;
            }
        }

        if (isset($context['_union_work'])) {
            // A property that takes null or another class tries each of them, and an
            // unknown field says that it is the next one. The path goes along.
            throw new ExtraAttributesException(array_map(static fn (NotNormalizableValueException $error): string => (string) $error->getPath(), $unknown), $extraAttributesException);
        }

        // Read again without them, so the answer has everything that is wrong.
        $object = $this->objects->denormalize($data, $type, $format, $lenient);
        array_push($collected, ...$unknown);

        return $object;
    }

    /**
     * @return array<string, bool>
     */
    public function getSupportedTypes(?string $format): array
    {
        return ['object' => false];
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return list<NotNormalizableValueException>
     */
    private function errorsOf(ExtraAttributesException $exception, array $context): array
    {
        $parent = $context['deserialization_path'] ?? '';
        $prefix = !\is_string($parent) || $parent === '' ? '' : $parent . '.';

        // The name has its path from symfony/serializer 8.1, and here when it comes from inside.
        return array_values(array_map(
            static fn (string $name): NotNormalizableValueException => NotNormalizableValueException::createForUnexpectedDataType(self::MESSAGE, null, [], str_starts_with($name, $prefix) ? $name : $prefix . $name, true),
            $exception->getExtraAttributes(),
        ));
    }
}
