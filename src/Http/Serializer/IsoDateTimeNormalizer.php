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

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;
use Middag\Framework\Shared\Date\IsoDateParser;
use Middag\Framework\Shared\Date\UtcInputTimeZoneProvider;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * The serializer's date normalizer, with the framework's date input rule.
 *
 * A date string whose context declares no format (`datetime_format`) is read by
 * {@see IsoDateParser::parseApiInput()}, the machine-to-machine rule (unless
 * the context carries {@see self::FORM_INPUT_KEY}, below): ISO 8601 only (`YYYY-MM-DD`, or `YYYY-MM-DDTHH:MM` with optional seconds, fraction
 * and offset), and a date-time must carry an offset (`Z` or `±HH:MM`). Relative
 * text (`next monday`), slashes (`11/12/2026`), a date-time without an offset,
 * an impossible date and a number are refused, which the request mapping turns
 * into a 422. A calendar date becomes 00:00 in the input time zone of
 * {@see InputTimeZoneProviderInterface} (UTC by default); a client never sets
 * it. This is a deliberate exception to Symfony, whose normalizer falls
 * through to PHP's `new DateTime()` parser.
 *
 * A property declared with `#[Field]` is a form field a person fills in, and
 * {@see FieldDateInputLoader} sets {@see self::FORM_INPUT_KEY} in its context:
 * the value is read by {@see IsoDateParser::parseFormInput()}, so a date-time
 * without an offset is read in the input time zone instead of being refused.
 * The grammar is the same; only the missing offset is treated differently.
 *
 * A `datetime_timezone` in the context does not change how the value is read
 * (the provider is the one source of the input time zone): the instant read is
 * then expressed in that zone, the same instant with a different offset, as
 * Symfony's normalizer does with that key.
 *
 * A `#[Context]` or a mapped argument that sets its own `datetime_format` keeps
 * Symfony's behaviour for that format, with two exceptions. A value without an
 * offset is read in the input time zone, unless the context has a
 * `datetime_timezone`, and not in the zone of the server. And a string the format parses
 * only by rolling an impossible calendar date over (`2026-13-45`,
 * `2026-02-30`) is refused. Normalizing (a date to a string) is untouched
 * and keeps the RFC 3339 default.
 *
 * The class wraps the Symfony normalizer because that one is final.
 *
 * @internal
 */
final readonly class IsoDateTimeNormalizer implements DenormalizerInterface, NormalizerInterface
{
    /**
     * The denormalization context key that selects the form rule (human
     * input) for a date property. {@see FieldDateInputLoader} sets it on a
     * `#[Field]` date property.
     */
    public const string FORM_INPUT_KEY = self::class . '::form_input';

    private InputTimeZoneProviderInterface $timeZones;

    private IsoDateParser $parser;

    public function __construct(
        private DateTimeNormalizer $inner = new DateTimeNormalizer(),
        ?InputTimeZoneProviderInterface $timeZones = null,
    ) {
        $this->timeZones = $timeZones ?? new UtcInputTimeZoneProvider();
        $this->parser = new IsoDateParser($this->timeZones);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): DateTimeInterface
    {
        if (is_string($data) && '' !== trim($data) && !array_key_exists(DateTimeNormalizer::FORMAT_KEY, $context)) {
            return $this->iso($data, $type, $context);
        }

        // Symfony reads a value without an offset in this zone, and in the one of
        // the server when it is not set.
        $context[DateTimeNormalizer::TIMEZONE_KEY] ??= $this->timeZones->inputTimeZone();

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
        // The decorated normalizer handles date-times only, so it answers with
        // the formatted string; the cast states that against its wider type.
        return (string) $this->inner->normalize($data, $format, $context);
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

    /**
     * @param array<string, mixed> $context
     */
    private function iso(string $data, string $type, array $context): DateTimeInterface
    {
        $formInput = ($context[self::FORM_INPUT_KEY] ?? false) === true;
        $instant = $formInput ? $this->parser->parseFormInput($data) : $this->parser->parseApiInput($data);

        if (!$instant instanceof DateTimeImmutable) {
            throw NotNormalizableValueException::createForUnexpectedDataType(
                $formInput
                    ? sprintf('The date "%s" is not an ISO 8601 date (YYYY-MM-DD) or date-time (YYYY-MM-DDTHH:MM[:SS[.fraction]], optional Z or ±HH:MM).', $data)
                    : sprintf('The date "%s" is not an ISO 8601 date (YYYY-MM-DD) or date-time with an offset (YYYY-MM-DDTHH:MM[:SS[.fraction]] and Z or ±HH:MM).', $data),
                $data,
                ['string'],
                $context['deserialization_path'] ?? null,
                true,
            );
        }

        $outputZone = $context[DateTimeNormalizer::TIMEZONE_KEY] ?? null;

        if (is_string($outputZone) && $outputZone !== '') {
            $outputZone = new DateTimeZone($outputZone);
        }

        if ($outputZone instanceof DateTimeZone) {
            $instant = $instant->setTimezone($outputZone);
        }

        if ($type === DateTimeInterface::class || $type === DateTimeImmutable::class) {
            return $instant;
        }

        if (is_a($type, DateTime::class, true) || is_a($type, DateTimeImmutable::class, true)) {
            return $type::createFromInterface($instant);
        }

        return $instant;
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
