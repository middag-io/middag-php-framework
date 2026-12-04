<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form\Input;

use Middag\Framework\Form\Schema\SchemaFields;
use Middag\Ui\Block\Contract\LayoutElementInterface;
use Middag\Ui\Form\Contract\FieldInterface;
use Middag\Ui\Shared\Enum\FieldType;

/**
 * Normalizes a submitted form payload against the schema, field by field.
 *
 * For every declared field, in this order:
 *
 * - a read-only field is discarded: whatever was posted for it is dropped, so
 *   a client can never change a value the form shows as fixed;
 * - a string is trimmed (whitespace and invisible characters, as Laravel's
 *   `Str::trim()`), except a password, which is never trimmed; an empty string
 *   becomes `null`; both steps run inside arrays;
 * - the value takes the field's type: an integer string becomes an `int` for
 *   an INT or DURATION field, a numeric string a `float` for a FLOAT or SLIDER
 *   field; a checkbox or switch is a `bool` and an absent one is `false`; a
 *   value that does not convert stays as posted, so the typed constraint of
 *   the validator reports it. A multi-value field drops its empty entries.
 *
 * Keys the schema does not declare pass through untouched (the form state
 * keeps the whole submission to repopulate it); `AbstractForm::validated()`
 * never returns them.
 *
 * @internal
 */
final class InputNormalizer
{
    /** Characters `Illuminate\Support\Str::trim()` removes besides `\s`. */
    private const string INVISIBLE = '\x{0009}\x{0020}\x{00A0}\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180E}\x{2000}-\x{200F}\x{202F}\x{205F}\x{2060}-\x{2064}\x{206A}-\x{206F}\x{3000}\x{2800}\x{3164}\x{FEFF}\x{FFA0}\x{1D159}\x{1D173}-\x{1D17A}\x{E0020}';

    /**
     * @param array<int, FieldInterface|LayoutElementInterface> $schema
     * @param array<string, mixed>                              $input
     *
     * @return array<string, mixed>
     */
    public function normalize(array $schema, array $input): array
    {
        $output = $input;

        foreach (SchemaFields::flatten($schema) as $field) {
            $definition = $field->toDefinition();
            $name = $definition->name;

            if ($definition->type === FieldType::Static || $definition->type === FieldType::Header) {
                continue;
            }

            if (($definition->attributes['readonly'] ?? false) === true) {
                unset($output[$name]);

                continue;
            }

            if ($definition->type === FieldType::Checkbox || $definition->type === FieldType::Switch) {
                $output[$name] = $this->toBool($input[$name] ?? false);

                continue;
            }

            if (!array_key_exists($name, $input)) {
                continue;
            }

            $value = $this->clean($input[$name], $definition->type !== FieldType::Password);

            if (is_array($value) && in_array($definition->type, [FieldType::Multiselect, FieldType::Tags], true)) {
                $value = array_values(array_filter($value, static fn (mixed $entry): bool => $entry !== null));
            }

            $output[$name] = $this->coerce($definition->type, $value);
        }

        return $output;
    }

    /**
     * Trim (unless told not to) and turn `''` into `null`, recursively.
     */
    private function clean(mixed $value, bool $trim): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $entry): mixed => $this->clean($entry, $trim), $value);
        }

        if (!is_string($value)) {
            return $value;
        }

        if ($trim) {
            $value = preg_replace('~^[\s' . self::INVISIBLE . ']+|[\s' . self::INVISIBLE . ']+$~u', '', $value) ?? trim($value);
        }

        return $value === '' ? null : $value;
    }

    private function coerce(FieldType $type, mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }

        return match ($type) {
            FieldType::Int, FieldType::Duration => $this->toInt($value) ?? $value,
            FieldType::Float, FieldType::Slider => is_numeric($value) && is_finite((float) $value) ? (float) $value : $value,
            default => $value,
        };
    }

    /**
     * An integer string as `int`, or null when it is not one or overflows.
     */
    private function toInt(string $value): ?int
    {
        if (preg_match('/^([+-]?)0*(\d+)$/', $value, $match) !== 1) {
            return null;
        }

        $int = (int) $value;

        return (string) $int === ($match[1] === '-' ? '-' : '') . $match[2] ? $int : null;
    }

    /**
     * A posted checkbox value as `bool`; a string that is not a boolean stays
     * as posted so the type constraint reports it.
     */
    private function toBool(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return false;
        }

        if (is_string($value)) {
            $value = trim($value);

            return $value === '' ? false : (filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $value);
        }

        return is_scalar($value) ? (bool) $value : $value;
    }
}
