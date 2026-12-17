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

use Middag\Ui\Form\FieldConstraints;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Maps the HTML5 client hints of a ui {@see FieldConstraints} to the Symfony
 * constraints that enforce them on the server. One row per key, and no key the
 * ui schema lacks:
 *
 * | key         | constraint                                                  |
 * |-------------|-------------------------------------------------------------|
 * | `required`  | `NotBlank`                                                  |
 * | `min`       | `GreaterThanOrEqual`                                        |
 * | `max`       | `LessThanOrEqual`                                           |
 * | `minLength` | `Length(min)`                                               |
 * | `maxLength` | `Length(max)`                                               |
 * | `pattern`   | `Regex` over {@see PatternCompiler} (whole value, no flags) |
 * | `step`      | multiple of `step` counted from `min` (or from 0)           |
 *
 * A `step` that is not a positive number (`any`) adds nothing.
 *
 * @internal
 */
final class FieldConstraintsMap
{
    private function __construct() {}

    /**
     * @return list<Constraint>
     */
    public static function map(FieldConstraints $constraints): array
    {
        $out = [];

        if ($constraints->required) {
            $out[] = new Assert\NotBlank();
        }

        array_push($out, ...self::bounds($constraints->min, $constraints->max, $constraints->step));

        array_push($out, ...self::length($constraints->minLength, $constraints->maxLength));

        if ($constraints->pattern !== null) {
            $out[] = self::pattern($constraints->pattern);
        }

        return $out;
    }

    /**
     * Numeric `min`, `max` and `step` (a float bound is accepted here, as the
     * numeric fields take one, though a ui constraint carries integers).
     *
     * @return list<Constraint>
     */
    public static function bounds(float|int|null $min, float|int|null $max, float|int|string|null $step): array
    {
        $out = [];

        if ($min !== null) {
            $out[] = new Assert\GreaterThanOrEqual($min);
        }

        if ($max !== null) {
            $out[] = new Assert\LessThanOrEqual($max);
        }

        $stepSize = is_numeric($step) ? (float) $step : 0.0;

        if ($stepSize > 0.0) {
            $base = (float) ($min ?? 0);
            $out[] = new Assert\Callback(static function (mixed $value, ExecutionContextInterface $context) use ($base, $stepSize, $step): void {
                if (!is_int($value) && !is_float($value) && (!is_string($value) || !is_numeric($value))) {
                    return; // the typed constraint reports it
                }

                if (!self::isMultiple((float) $value - $base, $stepSize)) {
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
     * The bounds are clamped to the range Assert\Length accepts (a minimum of
     * at least 0, a maximum of at least 1): a field declaring a negative
     * length constrains nothing, and the constraint rejects such a value.
     *
     * @return list<Constraint>
     */
    public static function length(?int $min, ?int $max): array
    {
        $out = [];

        if ($min !== null) {
            $out[] = new Assert\Length(min: max(0, $min));
        }

        if ($max !== null) {
            $out[] = new Assert\Length(max: max(1, $max));
        }

        return $out;
    }

    public static function pattern(string $pattern): WholeValuePattern
    {
        return new WholeValuePattern(PatternCompiler::compile($pattern), $pattern);
    }

    /**
     * Whether `$distance` is a whole number of `$step`s, with the tolerance
     * floating point needs (`0.3` is a multiple of `0.1`).
     */
    public static function isMultiple(float $distance, float $step): bool
    {
        $quotient = $distance / $step;

        // The tolerance is absolute, in steps: a relative one grows with the
        // value and lets a large number off the step through.
        return abs($quotient - round($quotient)) <= 1e-6;
    }
}
