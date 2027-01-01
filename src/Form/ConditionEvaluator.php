<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form;

use Middag\Framework\Form\Validation\EcmaScriptPattern;
use Middag\Framework\Shared\Util\Debug;
use Middag\Ui\Condition\Condition;
use Middag\Ui\Shared\Enum\ConditionOperator;
use Stringable;

/**
 * Evaluates a condition against a set of form values.
 *
 * Stateless: each call to evaluate() is independent.
 * All operators from ConditionOperator are handled via a single match expression.
 *
 * Semantics (the server side of the `middag-io/ui` FormCondition contract):
 *
 * - `equals`, `not_equals`, `in`, `not_in`: compared as text, because the
 *   screen receives the condition value as text: `18` and `'18'` are the same,
 *   and `true` is `'true'`. As on the screen, null and a missing key are not
 *   `''`; {@see FieldVisibility} says which of them an empty field is.
 * - `gt`, `gte`, `lt`, `lte`: compared as numbers. When one side is missing or
 *   is not a number, the answer is no: a missing age is not under 18.
 * - `truthy`/`falsy`: falsy is null, false, 0, '0', '' and []; every other
 *   value is truthy (PHP's boolean cast).
 * - `empty`: a missing key, null, '' or []. Unlike `falsy`, 0, '0' and false
 *   are not empty.
 * - `matches`: the condition value is a regular expression pattern in the
 *   subset that ECMAScript (without flags) and PCRE share, without delimiters
 *   or flags (for example `^[a-z]+$`, never `/^[a-z]+$/i`). The evaluator
 *   translates it so it matches as the client's `new RegExp(pattern)` does:
 *   `\d`, `\w` and `\b` are ASCII-only, `\s` and `.` use the ECMAScript sets,
 *   `\uXXXX` (and a surrogate pair of them) is a code point, `[]` never
 *   matches and `[^]` matches any character. PCRE-only syntax (inline flags
 *   such as `(?i)`, `(*VERB)`, `\Q...\E`, `\A`, `\z`, `\p{..}`, `\x{..}`,
 *   possessive quantifiers, atomic groups) is rejected. A rejected pattern, a
 *   pattern PCRE cannot compile, or a non-string field value evaluates to
 *   false without emitting a warning; the reason goes to Debug::trace().
 *   The subject is matched by code point, so a character outside the Basic
 *   Multilingual Plane counts as one character, where ECMAScript without the
 *   `u` flag sees two code units.
 *
 * @internal
 */
final class ConditionEvaluator
{
    /**
     * Evaluate a condition against the given form values.
     *
     * @param Condition            $cond   the condition to evaluate
     * @param array<string, mixed> $values current form values keyed by field name
     *
     * @return bool true when the condition is satisfied
     */
    public function evaluate(Condition $cond, array $values): bool
    {
        $actual = $values[$cond->field] ?? null;
        $text = array_key_exists($cond->field, $values) ? $this->fieldText($actual) : 'undefined';

        return match ($cond->operator) {
            ConditionOperator::Eq => $this->isSame($text, $cond->value),
            ConditionOperator::Neq => !$this->isSame($text, $cond->value),
            ConditionOperator::In => is_array($cond->value) && $this->isOneOf($text, $cond->value),
            ConditionOperator::NotIn => is_array($cond->value) && !$this->isOneOf($text, $cond->value),
            ConditionOperator::Gt => $this->compare($actual, $cond->value, static fn (float|int $a, float|int $b): bool => $a > $b),
            ConditionOperator::Gte => $this->compare($actual, $cond->value, static fn (float|int $a, float|int $b): bool => $a >= $b),
            ConditionOperator::Lt => $this->compare($actual, $cond->value, static fn (float|int $a, float|int $b): bool => $a < $b),
            ConditionOperator::Lte => $this->compare($actual, $cond->value, static fn (float|int $a, float|int $b): bool => $a <= $b),
            ConditionOperator::Truthy => (bool) $actual,
            ConditionOperator::Falsy => !$actual,
            ConditionOperator::Exists => array_key_exists($cond->field, $values) && $actual !== null,
            ConditionOperator::Empty => !array_key_exists($cond->field, $values) || $actual === null || $actual === '' || $actual === [],
            ConditionOperator::Matches => is_string($actual) && is_string($cond->value) && $this->matches($cond->value, $actual),
        };
    }

    /**
     * The value of a condition as the text the screen receives.
     */
    public static function wireText(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_scalar($value) || $value instanceof Stringable ? (string) $value : '';
    }

    /**
     * Whether a field and a condition value are the same text on the screen.
     */
    private function isSame(?string $text, mixed $expected): bool
    {
        return $text !== null && !is_array($expected) && $text === self::wireText($expected);
    }

    /**
     * @param array<mixed> $expected
     */
    private function isOneOf(?string $text, array $expected): bool
    {
        foreach ($expected as $value) {
            if ($this->isSame($text, $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A field value as the text the screen compares: a boolean is `true` or
     * `false`, null is `null`, and a list is its entries joined by a comma, where
     * null is empty. Null when it has no text, such as a file.
     */
    private function fieldText(mixed $value): ?string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null) {
            return 'null';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        if (!is_array($value)) {
            return null;
        }

        $texts = array_map(fn (mixed $entry): ?string => $entry === null ? '' : $this->fieldText($entry), $value);

        return in_array(null, $texts, true) ? null : implode(',', $texts);
    }

    /**
     * @param callable(float|int, float|int): bool $holds
     */
    private function compare(mixed $actual, mixed $expected, callable $holds): bool
    {
        $left = $this->number($actual);
        $right = $this->number($expected);

        return $left !== null && $right !== null && $holds($left, $right);
    }

    private function number(mixed $value): float|int|null
    {
        if (is_bool($value)) {
            return (int) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            $value += 0;
        }

        return is_int($value) || (is_float($value) && is_finite($value)) ? $value : null;
    }

    /**
     * Test a delimiter-less pattern against a subject.
     *
     * The pattern is translated to PCRE (see EcmaScriptPattern) and compiled in UTF
     * mode through the `(*UTF)` verb rather than the `u` modifier: in PHP the
     * `u` modifier also turns on Unicode properties for `\d`, `\w`, `\s` and
     * `\b`, which the `v` flag of ECMAScript keeps ASCII-only. `D` makes `$`
     * match only at the very end of the subject, as in ECMAScript.
     *
     * @param string $pattern a pattern in the shared ECMAScript/PCRE subset, without delimiters or flags
     * @param string $subject the field value
     *
     * @return bool true on a match; false on no match, an invalid subject or an invalid or rejected pattern
     */
    private function matches(string $pattern, string $subject): bool
    {
        if (preg_match('//u', $subject) !== 1) {
            return false;
        }

        $translated = EcmaScriptPattern::toPcre($pattern);

        if ($translated === null) {
            Debug::trace(sprintf('Form condition pattern "%s" is not in the supported ECMAScript subset; it never matches.', $pattern));

            return false;
        }

        // An invalid pattern makes preg_match() warn and return false.
        set_error_handler(static fn (): bool => true);

        try {
            $result = preg_match('/(*UTF)' . $translated . '/D', $subject);
        } finally {
            restore_error_handler();
        }

        if ($result === false) {
            Debug::trace(sprintf('Form condition pattern "%s" does not compile; it never matches.', $pattern));
        }

        return $result === 1;
    }
}
