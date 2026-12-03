<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form;

use Middag\Framework\Shared\Util\Debug;
use Middag\Ui\Condition\Condition;
use Middag\Ui\Shared\Enum\ConditionOperator;

/**
 * Evaluates a condition against a set of form values.
 *
 * Stateless: each call to evaluate() is independent.
 * All operators from ConditionOperator are handled via a single match expression.
 *
 * Semantics (the server side of the `middag-io/ui` FormCondition contract):
 *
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
     * The ECMAScript WhiteSpace and LineTerminator characters, as the body of
     * a PCRE character class.
     */
    private const string JS_WHITESPACE = '\t\n\x{0B}\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

    /**
     * The ECMAScript LineTerminator characters, which `.` does not match.
     */
    private const string JS_LINE_TERMINATORS = '\n\r\x{2028}\x{2029}';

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

        return match ($cond->operator) {
            ConditionOperator::Eq => $actual === $cond->value,
            ConditionOperator::Neq => $actual !== $cond->value,
            ConditionOperator::In => is_array($cond->value) && in_array($actual, $cond->value, true),
            ConditionOperator::NotIn => is_array($cond->value) && !in_array($actual, $cond->value, true),
            ConditionOperator::Gt => $actual > $cond->value,
            ConditionOperator::Gte => $actual >= $cond->value,
            ConditionOperator::Lt => $actual < $cond->value,
            ConditionOperator::Lte => $actual <= $cond->value,
            ConditionOperator::Truthy => (bool) $actual,
            ConditionOperator::Falsy => !$actual,
            ConditionOperator::Exists => array_key_exists($cond->field, $values) && $actual !== null,
            ConditionOperator::Empty => !array_key_exists($cond->field, $values) || $actual === null || $actual === '' || $actual === [],
            ConditionOperator::Matches => is_string($actual) && is_string($cond->value) && $this->matches($cond->value, $actual),
        };
    }

    /**
     * Test a delimiter-less pattern against a subject.
     *
     * The pattern is translated to PCRE (see translate()) and compiled in UTF
     * mode through the `(*UTF)` verb rather than the `u` modifier: in PHP the
     * `u` modifier also turns on Unicode properties for `\d`, `\w`, `\s` and
     * `\b`, which ECMAScript without flags keeps ASCII-only. `D` makes `$`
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

        $translated = $this->translate($pattern);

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

    /**
     * Translate an ECMAScript pattern (no flags) to the PCRE pattern that
     * matches the same strings, or null when it uses syntax outside the
     * subset both engines share.
     *
     * Each unescaped `/` is escaped so it cannot close the delimiters, and an
     * escape sequence the source already holds (including `\/`) keeps its
     * meaning.
     */
    private function translate(string $pattern): ?string
    {
        $out = '';
        $length = strlen($pattern);
        $inClass = false;

        for ($i = 0; $i < $length; ++$i) {
            $char = $pattern[$i];

            if ($char === '\\') {
                $escape = $this->translateEscape($pattern, $i, $inClass);

                if ($escape === null) {
                    return null;
                }

                $out .= $escape;

                continue;
            }

            if ($inClass) {
                if ($char === ']') {
                    $inClass = false;
                    $out .= ']';
                } elseif ($char === '[' || $char === '/') {
                    // "[" is literal in an ECMAScript class; in PCRE it may open a POSIX class.
                    $out .= '\\' . $char;
                } else {
                    $out .= $char;
                }

                continue;
            }

            switch ($char) {
                case '[':
                    if (substr($pattern, $i + 1, 1) === ']') {
                        $out .= '(?!)';
                        ++$i;
                    } elseif (substr($pattern, $i + 1, 2) === '^]') {
                        $out .= '[\s\S]';
                        $i += 2;
                    } else {
                        $inClass = true;
                        $out .= '[';

                        if (substr($pattern, $i + 1, 1) === '^') {
                            $out .= '^';
                            ++$i;
                        }
                    }

                    break;

                case '(':
                    $next = substr($pattern, $i + 1, 1);

                    if ($next === '*') {
                        return null;
                    }

                    if ($next === '?') {
                        // Only (?: (?= (?! (?<= (?<! and (?<name> exist in ECMAScript.
                        if (preg_match('/\G\?(?::|=|!|<[=!A-Za-z_$])/', $pattern, $m, 0, $i + 1) !== 1) {
                            return null;
                        }

                        $out .= '(?';
                        ++$i;

                        break;
                    }

                    $out .= '(';

                    break;

                case '*':
                case '+':
                case '?':
                    // A quantifier followed by "+" is possessive in PCRE and a syntax error in ECMAScript.
                    if (substr($pattern, $i + 1, 1) === '+') {
                        return null;
                    }

                    $out .= $char;

                    break;

                case '.':
                    $out .= '[^' . self::JS_LINE_TERMINATORS . ']';

                    break;

                case '/':
                    $out .= '\/';

                    break;

                default:
                    $out .= $char;
            }
        }

        return $inClass ? null : $out;
    }

    /**
     * Translate the escape sequence that starts at `$i` (the backslash),
     * advancing `$i` to its last byte, or return null when ECMAScript and PCRE
     * read it differently and it has no translation.
     */
    private function translateEscape(string $pattern, int &$i, bool $inClass): ?string
    {
        if ($i + 1 >= strlen($pattern)) {
            return null;
        }

        $char = $pattern[++$i];

        switch ($char) {
            case 'd':
            case 'D':
            case 'w':
            case 'W':
            case 'b':
            case 'B':
            case 't':
            case 'n':
            case 'r':
            case 'f':
                // Without Unicode properties, PCRE reads these as ECMAScript does.
                return '\\' . $char;

            case 's':
                return $inClass ? self::JS_WHITESPACE : '[' . self::JS_WHITESPACE . ']';

            case 'S':
                // A negated set has no equivalent inside a class.
                return $inClass ? null : '[^' . self::JS_WHITESPACE . ']';

            case 'v':
                return '\x{0B}';

            case '0':
                // "\0" followed by a digit is a legacy octal escape.
                return preg_match('/\G[0-9]/', $pattern, $m, 0, $i + 1) === 1 ? null : '\x{0}';

            case 'c':
                if (preg_match('/\G[A-Za-z]/', $pattern, $m, 0, $i + 1) !== 1) {
                    return null;
                }

                ++$i;

                return '\c' . $m[0];

            case 'x':
                if (preg_match('/\G[0-9A-Fa-f]{2}/', $pattern, $m, 0, $i + 1) !== 1) {
                    return null;
                }

                $i += 2;

                return '\x{' . $m[0] . '}';

            case 'u':
                return $this->translateUnicodeEscape($pattern, $i);

            case 'k':
                // A named back reference, "\k<name>", reads the same in PCRE.
                return substr($pattern, $i + 1, 1) === '<' ? '\k' : null;
        }

        if ($char >= '1' && $char <= '9') {
            return '\\' . $char;
        }

        // Any other letter or digit is either PCRE-only (\A, \z, \Q, \p, ...)
        // or an ECMAScript legacy identity escape: neither is supported.
        // (Checked as ASCII: ctype_alnum() follows the locale.)
        if (preg_match('/[A-Za-z0-9]/', $char) === 1) {
            return null;
        }

        // An escaped syntax character (or "/", or a non-ASCII byte) is literal in both.
        return '\\' . $char;
    }

    /**
     * Translate `\uXXXX` (with `$i` on the "u") to a code point, joining a
     * high and low surrogate pair into one; a lone surrogate is rejected.
     */
    private function translateUnicodeEscape(string $pattern, int &$i): ?string
    {
        if (preg_match('/\G[0-9A-Fa-f]{4}/', $pattern, $m, 0, $i + 1) !== 1) {
            return null;
        }

        $unit = (int) hexdec($m[0]);
        $i += 4;

        if ($unit < 0xD800 || $unit > 0xDFFF) {
            return sprintf('\x{%X}', $unit);
        }

        if ($unit > 0xDBFF || preg_match('/\G\\\u(d[c-f][0-9a-f]{2})/i', $pattern, $low, 0, $i + 1) !== 1) {
            return null;
        }

        $i += 6;

        return sprintf('\x{%X}', 0x10000 + (($unit - 0xD800) << 10) + ((int) hexdec($low[1]) - 0xDC00));
    }
}
