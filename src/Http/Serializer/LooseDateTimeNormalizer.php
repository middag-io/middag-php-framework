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

use DateTimeImmutable;
use DateTimeInterface;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * The request serializer's date normalizer: a date string that carries no
 * format of its own in the context is parsed by PHP's date parser, as it always
 * was, so a form field `2026-12-24` becomes a date.
 *
 * Symfony 8.1 deprecates that implicit loose parse (and 9.0 will reject it)
 * unless the context says `datetime_format => null`. This class says so, once,
 * for the framework's serializer; a `#[Context]` or a mapped argument that sets
 * its own `datetime_format` still wins.
 * A string that the format parses but only by rolling an impossible calendar date
 * over (`2026-13-45`, `2026-02-30`) is refused like an out-of-format one. Normalizing (a date to a string) is
 * untouched and keeps the RFC 3339 default.
 *
 * The class wraps the Symfony normalizer because that one is final.
 *
 * @internal
 */
final readonly class LooseDateTimeNormalizer implements DenormalizerInterface, NormalizerInterface
{
    public function __construct(private DateTimeNormalizer $inner = new DateTimeNormalizer()) {}

    /**
     * @param array<string, mixed> $context
     */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): DateTimeInterface
    {
        if (is_string($data) && !array_key_exists(DateTimeNormalizer::FORMAT_KEY, $context)) {
            $context[DateTimeNormalizer::FORMAT_KEY] = null;
        }

        $date = $this->inner->denormalize($data, $type, $format, $context);

        $dateFormat = $context[DateTimeNormalizer::FORMAT_KEY] ?? null;

        // `createFromFormat()` rolls an impossible calendar date over
        // (`2026-13-45` becomes 2027-02-14) and only reports a warning, so the
        // inner normalizer accepts it. Parse once more and refuse a warning.
        if (is_string($data) && is_string($dateFormat) && $this->rolledOver($data, $dateFormat)) {
            throw NotNormalizableValueException::createForUnexpectedDataType(
                sprintf('The date "%s" does not exist in the calendar (format "%s").', $data, $dateFormat),
                $data,
                ['string'],
                $context['deserialization_path'] ?? null,
                true,
            );
        }

        return $date;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return $this->inner->supportsDenormalization($data, $type, $format, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): string
    {
        return $this->inner->normalize($data, $format, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $this->inner->supportsNormalization($data, $format, $context);
    }

    /**
     * @return array<class-string|string, null|bool>
     */
    public function getSupportedTypes(?string $format): array
    {
        return $this->inner->getSupportedTypes($format);
    }

    private function rolledOver(string $data, string $dateFormat): bool
    {
        if (!DateTimeImmutable::createFromFormat($dateFormat, $data) instanceof DateTimeImmutable) {
            return false;
        }

        $errors = DateTimeImmutable::getLastErrors();

        return is_array($errors) && $errors['warning_count'] > 0;
    }
}
