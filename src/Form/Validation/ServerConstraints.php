<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form\Validation;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use LogicException;
use Middag\Framework\Security\UnicodePasswordHasher;
use Middag\Framework\Shared\Date\IsoDateGrammar;
use Middag\Ui\Form\FieldConstraints;
use Middag\Ui\Form\FieldDefinition;
use Middag\Ui\Form\FileValue;
use Middag\Ui\Shared\Enum\FieldType;
use SplFileInfo;
use Symfony\Component\HttpFoundation\File\File as HttpFile;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Composite;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Throwable;

/**
 * The server-side constraints of a field, by what the field is.
 *
 * - {@see self::typeConstraints()}: the typed constraint of every
 *   {@see FieldType}, so a value of the wrong type is a violation instead of
 *   reaching a validator that cannot read it. The match has no default: a new
 *   case of the ui enum fails here (and in FieldTypeCoverageTest) until it
 *   is given one.
 * - {@see self::forField()}: number `min`/`max`/`step`, text length and
 *   pattern, and the file `maxSize` and `accept`, from the field attributes
 *   and its `FieldConstraints`.
 * - {@see self::limits()}: the limit that every text and every list has.
 * - {@see self::dateConstraints()}: the date `min`/`max`/`step`. The ui wire
 *   does carry date hints (`min`, `max` and `step` on a `date` or `datetime`
 *   component), but this renderer never emits these bounds as hints, so they
 *   are enforced here and nowhere else.
 *
 * @internal
 */
final class ServerConstraints
{
    /** The longest text, in characters, of a field that says no limit. */
    public const int DEFAULT_MAX_LENGTH = 10_000;

    /** The longest list of a field that says no limit. */
    public const int DEFAULT_MAX_ITEMS = 1_000;

    /** What the reading of a content answers for files of many types. */
    private const array DOUBTFUL_TYPES = [
        'application/octet-stream', 'application/zip', 'application/xml',
        'application/x-ole-storage', 'application/cdfv2', 'application/json',
        'application/gzip', 'application/ogg',
    ];

    /** The names that a server or a computer runs: one is accepted only when the content says the same. */
    private const array PROGRAMS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'phtml', 'phar', 'asp', 'aspx', 'jsp', 'cgi',
        'shtml', 'xhtml', 'hta', 'swf', 'exe',
    ];

    private function __construct() {}

    /**
     * The limits of a text and of a list, for the value received: the ones that
     * the field says, or the default ones. A text that says its own is left to
     * {@see self::forField()} or to its rule. A password has the limit of its type.
     *
     * @param list<Constraint> $rules the custom rules of the field
     *
     * @return list<Constraint>
     */
    public static function limits(FieldDefinition $def, mixed $value, array $rules): array
    {
        $isList = self::isList($def->type);
        $ownLength = isset($def->attributes['max']) || $def->constraints->maxLength !== null || self::ruleHasMax($rules, Assert\Length::class);

        if (is_array($value) && $isList) {
            $limits = [];
            $maxItems = $def->attributes['max_items'] ?? (self::ruleHasMax($rules, Assert\Count::class) ? null : self::DEFAULT_MAX_ITEMS);

            if ($maxItems !== null) {
                $limits[] = new Assert\Count(max: max(1, (int) $maxItems));
            }

            $maxLength = $def->attributes['max'] ?? ($ownLength ? null : self::DEFAULT_MAX_LENGTH);

            if ($maxLength !== null) {
                $limits[] = new Assert\All([new Sequentially([new Assert\Type('scalar'), self::longest((int) $maxLength, $value)])]);
            }

            return $limits === [] ? [] : [new Sequentially($limits)];
        }

        $isText = $isList || in_array($def->type, [
            FieldType::Text, FieldType::Textarea, FieldType::Richtext, FieldType::Otp, FieldType::Hidden,
            FieldType::Email, FieldType::Url, FieldType::Select, FieldType::NativeSelect, FieldType::Radio,
        ], true);

        return $isText && is_scalar($value) && !$ownLength ? [self::longest(self::DEFAULT_MAX_LENGTH, [$value])] : [];
    }

    /**
     * The constraint that checks the posted value has the field's type.
     *
     * @return list<Constraint>
     */
    public static function typeConstraints(FieldType $type): array
    {
        return match ($type) {
            FieldType::Text, FieldType::Textarea, FieldType::Richtext, FieldType::Otp,
            FieldType::Hidden, FieldType::Select, FieldType::NativeSelect, FieldType::Radio => [new Assert\Type('scalar')],
            // FW-023: the hasher refuses a password over MAX_PASSWORD_LENGTH
            // *bytes* and throws. The limit belongs to the type, so every
            // password field answers 422 instead, whatever its own maxLength,
            // and it counts bytes because the hasher does: 2049 multibyte
            // characters are 2049 codepoints but 4098 bytes. They are counted in
            // the form that is hashed, NFC.
            FieldType::Password => [new Sequentially([
                new Assert\Type('scalar'),
                new Assert\Length(max: PasswordHasherInterface::MAX_PASSWORD_LENGTH, normalizer: UnicodePasswordHasher::normalize(...), countUnit: Assert\Length::COUNT_BYTES),
            ])],
            FieldType::Email => [self::scalarThen(new Assert\Email())],
            FieldType::Url => [self::scalarThen(new Assert\Url(requireTld: false))],
            FieldType::Int => [new Assert\Type('int')],
            FieldType::Float, FieldType::Slider => [new Assert\Type(['int', 'float'])],
            FieldType::Duration => [new Sequentially([new Assert\Type('int'), new Assert\PositiveOrZero()])],
            FieldType::Checkbox, FieldType::Switch => [new Assert\Type('bool')],
            FieldType::Date => [self::scalarThen(new Assert\Date())],
            FieldType::DateTime => [self::scalarThen(new Assert\AtLeastOneOf(
                [new Callback(static function (mixed $value, ExecutionContextInterface $context): void {
                    if (!(IsoDateGrammar::read($value, new DateTimeZone('UTC'))['time'] ?? false)) {
                        $context->buildViolation('This value is not a valid date and time.')->addViolation();
                    }
                })],
                message: 'This value is not a valid date and time.',
                includeInternalMessages: false,
            ))],
            FieldType::Time => [self::scalarThen(new Assert\AtLeastOneOf(
                [new Assert\Time(withSeconds: false), new Assert\Time()],
                message: 'This value is not a valid time.',
                includeInternalMessages: false,
            ))],
            FieldType::Multiselect => [new Assert\Type('array')],
            FieldType::Tags => [new Sequentially([new Assert\Type('array'), new Assert\All([new Assert\Type('scalar')])])],
            FieldType::EntityPicker, FieldType::Autocomplete => [new Assert\Type(['scalar', 'array'])],
            // A file is an upload (SplFileInfo) or a host-built ui FileValue, never a posted array; forField() checks what it can measure.
            FieldType::File, FieldType::Static, FieldType::Header => [],
        };
    }

    /**
     * The constraints of the field's bounds and shape (not its type, and not
     * `NotBlank`).
     *
     * @return list<Constraint>
     */
    public static function forField(FieldDefinition $def): array
    {
        $attributes = $def->attributes;
        $constraints = FieldConstraintsMap::map(new FieldConstraints(
            min: $def->constraints->min,
            max: $def->constraints->max,
            minLength: $def->constraints->minLength,
            maxLength: $def->constraints->maxLength,
            pattern: $def->constraints->pattern,
            step: $def->constraints->step,
        ));

        $numeric = in_array($def->type, [FieldType::Int, FieldType::Float, FieldType::Slider], true);

        if ($numeric) {
            array_push($constraints, ...FieldConstraintsMap::bounds(
                self::number($attributes['min'] ?? null),
                self::number($attributes['max'] ?? null),
                self::number($attributes['step'] ?? null),
            ));
        } elseif (!in_array($def->type, [FieldType::Date, FieldType::DateTime, FieldType::File], true) && !self::isList($def->type)) {
            array_push($constraints, ...FieldConstraintsMap::length(
                isset($attributes['min']) ? (int) $attributes['min'] : null,
                isset($attributes['max']) ? (int) $attributes['max'] : null,
            ));

            if (isset($attributes['pattern'])) {
                $constraints[] = FieldConstraintsMap::pattern((string) $attributes['pattern']);
            }
        }

        if ($def->type === FieldType::File) {
            $constraints[] = self::fileConstraint($attributes);
        }

        return $constraints;
    }

    /**
     * The date `min_date`, `max_date` and `step`, as constraints on the parsed
     * {@see DateTimeImmutable} (see {@see self::parseDate()}). `step` counts
     * days for a DATE field and seconds for a DATETIME field, from `min_date`
     * (or from the epoch). A bound without an offset is read in `$zone`, the
     * input time zone (UTC when null), as the posted value is.
     *
     * @return list<Constraint>
     *
     * @throws LogicException when a configured bound is not a date
     */
    public static function dateConstraints(FieldDefinition $def, ?DateTimeZone $zone = null): array
    {
        $attributes = $def->attributes;
        $min = isset($attributes['min_date']) ? self::bound($def->type, (string) $attributes['min_date'], 'min_date', $zone) : null;
        $max = isset($attributes['max_date']) ? self::bound($def->type, (string) $attributes['max_date'], 'max_date', $zone) : null;
        $out = [];

        if ($min instanceof DateTimeImmutable) {
            $out[] = new Assert\GreaterThanOrEqual($min);
        }

        if ($max instanceof DateTimeImmutable) {
            $out[] = new Assert\LessThanOrEqual($max);
        }

        $step = self::number($attributes['step'] ?? null);

        if ($step !== null && $step > 0) {
            $unit = $def->type === FieldType::Date ? 86400 : 1;
            $base = $min instanceof DateTimeImmutable ? $min->getTimestamp() : 0;
            $out[] = new Callback(static function (mixed $value, ExecutionContextInterface $context) use ($step, $unit, $base): void {
                if ($value instanceof DateTimeImmutable && !FieldConstraintsMap::isMultiple((float) ($value->getTimestamp() - $base), (float) ($step * $unit))) {
                    $context->buildViolation('This value is not a multiple of {{ step }}.')
                        ->setParameter('{{ step }}', (string) $step)
                        ->setCode(ViolationMessages::STEP_ERROR)
                        ->addViolation();
                }
            });
        }

        return $out;
    }

    /**
     * A posted DATE or DATETIME string as an instant, or null when it is not an
     * ISO 8601 value of the field's kind ({@see IsoDateGrammar}): a DATE field
     * takes `YYYY-MM-DD` (00:00 in `$zone`), a DATETIME field takes
     * `YYYY-MM-DDTHH:MM` with optional seconds, fraction and offset. Without an
     * offset the value is read in `$zone`, the input time zone (UTC when null).
     */
    public static function parseDate(FieldType $type, mixed $value, ?DateTimeZone $zone = null): ?DateTimeImmutable
    {
        $read = IsoDateGrammar::read($value, $zone ?? new DateTimeZone('UTC'));

        if ($read === null || $read['time'] !== ($type === FieldType::DateTime)) {
            return null;
        }

        return $read['instant'];
    }

    /**
     * The limit in characters. A text that is not UTF-8 has no characters to
     * count, so its bytes are counted: it is not refused here for that.
     *
     * @param array<mixed> $texts
     */
    public static function longest(int $max, array $texts): Assert\Length
    {
        foreach ($texts as $text) {
            if (is_string($text) && !mb_check_encoding($text, 'UTF-8')) {
                return new Assert\Length(max: max(1, $max), charset: '8bit');
            }
        }

        return new Assert\Length(max: max(1, $max));
    }

    private static function isList(FieldType $type): bool
    {
        return in_array($type, [FieldType::Multiselect, FieldType::Tags, FieldType::EntityPicker, FieldType::Autocomplete], true);
    }

    /**
     * Whether a rule, alone or inside another one, says the largest length or
     * the largest count.
     *
     * @param array<Constraint>                        $rules
     * @param class-string<Assert\Count|Assert\Length> $class
     */
    private static function ruleHasMax(array $rules, string $class): bool
    {
        foreach ($rules as $rule) {
            if (($rule instanceof $class && $rule->max !== null) || ($rule instanceof Composite && self::ruleHasMax($rule->getNestedConstraints(), $class))) {
                return true;
            }
        }

        return false;
    }

    private static function scalarThen(Constraint $constraint): Sequentially
    {
        return new Sequentially([new Assert\Type('scalar'), $constraint]);
    }

    private static function number(mixed $value): float|int|null
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        return is_string($value) && is_numeric($value) ? $value + 0 : null;
    }

    private static function bound(FieldType $type, string $value, string $attribute, ?DateTimeZone $zone): DateTimeImmutable
    {
        $date = self::parseDate($type, $value, $zone);

        if ($date instanceof DateTimeImmutable) {
            return $date;
        }

        // A bound is the developer's configuration, not input: PHP's parser
        // reads it (a relative bound such as `today` is allowed).
        try {
            $date = new DateTimeImmutable($value, $zone ?? new DateTimeZone('UTC'));
        } catch (Exception) {
            throw new LogicException(sprintf('The %s "%s" of a date field is not a date.', $attribute, $value));
        }

        return $type === FieldType::Date ? $date->setTime(0, 0) : $date;
    }

    /**
     * The file checks: a failed upload, an empty file, `max_size` (bytes) and `accept`
     * (`.pdf`, `image/*`, `application/pdf`). A value whose size or type
     * cannot be read is refused when the matching limit is set, and a posted
     * array or string is refused as not a file.
     *
     * @param array<string, mixed> $attributes
     */
    private static function fileConstraint(array $attributes): Callback
    {
        $maxSize = isset($attributes['max_size']) ? (int) $attributes['max_size'] : null;
        $accept = self::acceptList($attributes['accept'] ?? null);

        return new Callback(static function (mixed $value, ExecutionContextInterface $context) use ($maxSize, $accept): void {
            if ($value instanceof UploadedFile && !$value->isValid()) {
                $context->buildViolation('The file could not be uploaded.')
                    ->setCode(File::NOT_READABLE_ERROR)
                    ->addViolation();

                return;
            }

            // Only what the server can measure is a file: a posted array or string
            // is the client's claim, never a measured file.
            if (!in_array($value, [null, '', []], true) && !$value instanceof SplFileInfo && !$value instanceof FileValue) {
                $context->buildViolation('The file could not be uploaded.')
                    ->setCode(File::NOT_READABLE_ERROR)
                    ->addViolation();

                return;
            }

            $info = self::fileInfo($value);

            if ($info['size'] === 0) {
                $context->buildViolation('An empty file is not allowed.')
                    ->setCode(File::EMPTY_ERROR)
                    ->addViolation();

                return;
            }

            if ($maxSize !== null && ($info['size'] === null || $info['size'] > $maxSize)) {
                $context->buildViolation('The file is too large. Allowed maximum size is {{ limit }} bytes.')
                    ->setParameter('{{ limit }}', (string) $maxSize)
                    ->setCode(File::TOO_LARGE_ERROR)
                    ->addViolation();
            }

            if ($accept !== [] && !self::accepted($info, $accept)) {
                $context->buildViolation('The file type is not allowed. Allowed types: {{ types }}.')
                    ->setParameter('{{ types }}', implode(', ', $accept))
                    ->setCode(File::INVALID_MIME_TYPE_ERROR)
                    ->addViolation();
            }
        });
    }

    /**
     * @return list<string>
     */
    private static function acceptList(mixed $accept): array
    {
        $tokens = is_array($accept) ? $accept : (is_string($accept) ? explode(',', $accept) : []);
        $out = [];

        foreach ($tokens as $token) {
            $token = strtolower(trim((string) $token));

            if ($token !== '') {
                $out[] = $token;
            }
        }

        return $out;
    }

    /**
     * What can be read of a posted file: its size in bytes, its type and its
     * name. An upload is measured from the file itself, never from what the
     * client declared.
     *
     * `measured` is true when the type was detected from a file's content, so
     * an extension of its name can be checked against it.
     *
     * @return array{size: null|int, mime: null|string, name: null|string, measured: bool}
     */
    private static function fileInfo(mixed $value): array
    {
        $info = ['size' => null, 'mime' => null, 'name' => null, 'measured' => false];

        try {
            if ($value instanceof UploadedFile) {
                $size = $value->getSize();

                return ['size' => is_int($size) ? $size : null, 'mime' => $value->getMimeType(), 'name' => $value->getClientOriginalName(), 'measured' => true];
            }

            if ($value instanceof SplFileInfo) {
                $file = $value instanceof HttpFile ? $value : new HttpFile($value->getPathname(), false);
                $size = $file->isFile() ? $file->getSize() : null;

                return ['size' => is_int($size) ? $size : null, 'mime' => $file->isFile() ? $file->getMimeType() : null, 'name' => $file->getFilename(), 'measured' => true];
            }
        } catch (Throwable) {
            return $info;
        }

        if ($value instanceof FileValue) {
            return ['size' => $value->size, 'mime' => $value->type, 'name' => $value->name, 'measured' => false];
        }

        return $info;
    }

    /**
     * A `.ext` token holds when the name has that extension and, for a file
     * measured from its content, when the detected type is one of that
     * extension too (as Symfony's `File(extensions:)` requires): a script
     * named `x.pdf` is not a PDF. A measured file whose name says one type and
     * whose content is of another is refused whatever the token.
     *
     * @param array{size: null|int, mime: null|string, name: null|string, measured: bool} $info
     * @param list<string>                                                                $accept
     */
    private static function accepted(array $info, array $accept): bool
    {
        $mime = $info['mime'] === null ? null : strtolower(trim(explode(';', $info['mime'])[0]));
        $extension = $info['name'] === null ? '' : strtolower(pathinfo($info['name'], PATHINFO_EXTENSION));

        if ($info['measured'] && self::contradicts($mime, $extension)) {
            return false;
        }

        foreach ($accept as $token) {
            if (str_starts_with($token, '.')) {
                if ($extension !== '' && substr($token, 1) === $extension && (!$info['measured'] || self::typeHasExtension($mime, $extension))) {
                    return true;
                }
            } elseif ($mime !== null && (str_ends_with($token, '/*') ? str_starts_with($mime, substr($token, 0, -1)) : $mime === $token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the name says one kind of file and the content is of another, such
     * as a picture named `report.pdf`, or a PDF named `page.html`.
     *
     * Kinds are compared, and not types: one format has several names, such as a
     * raw photo that is read as TIFF and a sound that is read as a video. Only a
     * content that is told with no doubt counts: a CSV is read as plain text, and
     * a document of an office as a compressed file. The name of a program is not
     * given that doubt.
     */
    private static function contradicts(?string $mime, string $extension): bool
    {
        $types = MimeTypes::getDefault();
        $named = $types->getMimeTypes($extension);

        if ($mime === null || in_array($mime, $named, true)) {
            return false;
        }

        if (in_array($extension, self::PROGRAMS, true)) {
            return true;
        }

        if ($named === [] || in_array($mime, self::DOUBTFUL_TYPES, true) || str_starts_with($mime, 'text/') || $types->getExtensions($mime) === []) {
            return false;
        }

        // An old name of the type of a PDF, which would make it a picture.
        $kinds = array_map(self::kind(...), array_diff($named, ['image/pdf']));

        return in_array('text', $kinds, true) || !in_array(self::kind($mime), $kinds, true);
    }

    private static function kind(string $mime): string
    {
        $kind = explode('/', $mime)[0];

        return $kind === 'audio' ? 'video' : $kind;
    }

    private static function typeHasExtension(?string $mime, string $extension): bool
    {
        // Symfony's File(extensions:) rule: the detected type must be one of
        // the types the extension stands for.
        return $mime !== null && in_array($mime, MimeTypes::getDefault()->getMimeTypes($extension), true);
    }
}
