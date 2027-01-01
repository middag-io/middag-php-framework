<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Persistence\Internal;

use InvalidArgumentException;

/**
 * An exact number as text, with a fixed number of decimal places. It works on
 * the digits, so no float is made of a value that came as text.
 *
 * A place too many is rounded as MySQL and PostgreSQL round it into the column:
 * a half goes away from zero.
 *
 * @internal
 */
final class ExactNumber
{
    /**
     * @throws InvalidArgumentException when the value is not a finite number
     */
    public static function of(mixed $value, int $places): string
    {
        if (!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/', self::text($value, $places), $parts) || ($parts[2] . ($parts[3] ?? '')) === '') {
            throw new InvalidArgumentException('A decimal cast takes a number, or a text with one, such as "10.40".');
        }

        $fraction = $parts[3] ?? '';
        $digits = $parts[2] . substr(str_pad($fraction, $places, '0'), 0, $places);

        if (($fraction[$places] ?? '0') >= '5') {
            $digits = self::plusOne($digits);
        }

        $digits = str_pad(ltrim($digits, '0'), $places + 1, '0', STR_PAD_LEFT);
        $sign = $parts[1] === '-' && trim($digits, '0') !== '' ? '-' : '';

        return $sign . ($places === 0 ? $digits : substr($digits, 0, -$places) . '.' . substr($digits, -$places));
    }

    private static function text(mixed $value, int $places): string
    {
        if (is_string($value) && preg_match('/^[+-]?[\d.]+$/', trim($value))) {
            return trim($value);
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (!is_float($value) && (!is_string($value) || !is_numeric($value))) {
            return '';
        }

        $number = (float) $value;

        if (!is_finite($number)) {
            return '';
        }

        // The shortest text that is this float, whatever the `precision` of the ini.
        $text = var_export($number, true);

        return str_contains($text, 'E') ? number_format($number, $places, '.', '') : $text;
    }

    private static function plusOne(string $digits): string
    {
        for ($position = strlen($digits) - 1; $position >= 0; --$position) {
            if ($digits[$position] !== '9') {
                $digits[$position] = (string) ((int) $digits[$position] + 1);

                return $digits;
            }

            $digits[$position] = '0';
        }

        return '1' . $digits;
    }
}
