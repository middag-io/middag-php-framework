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

use Middag\Framework\Form\ConditionEvaluator;

/**
 * Translates an ECMAScript pattern (no delimiters, no flags) to the PCRE
 * pattern that matches the same strings, or refuses it.
 *
 * The one implementation behind the `matches` condition
 * ({@see ConditionEvaluator}) and the field
 * `pattern` ({@see PatternCompiler}), so the server reads a pattern as the
 * client's `RegExp` does: `\d`, `\w` and `\b` are ASCII-only, `\s` and `.` use
 * the ECMAScript sets, `\uXXXX` (and a surrogate pair of them) is a code point,
 * `[]` never matches and `[^]` matches any character. PCRE-only syntax (inline
 * flags, `(*VERB)`, `\Q...\E`, `\A`, `\z`, `\x{..}`, possessive quantifiers,
 * atomic groups) is refused; `\p{..}` is refused too, except under the `v` flag
 * (see {@see self::toPcre()}).
 *
 * @internal
 */
final class EcmaScriptPattern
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

    private function __construct() {}

    /**
     * Translate an ECMAScript pattern (no flags) to the PCRE pattern that
     * matches the same strings, or null when it uses syntax outside the
     * subset both engines share.
     *
     * Each unescaped `/` is escaped so it cannot close the delimiters, and an
     * escape sequence the source already holds (including `\/`) keeps its
     * meaning.
     *
     * With `$unicode` (the `v` flag, which the browser applies to an HTML
     * `pattern` attribute) `\u{X...}` is a code point and the stricter grammar
     * of that mode applies: a pattern the browser would reject (a lone `{` or
     * `}`, `{,n}`, an unescaped `-` at a class edge, an unescaped `( ) { } / |`
     * or a doubled punctuator in a class, an identity escape such as `\-`
     * outside a class, a back reference to a group that does not exist, a
     * quantifier after a quantifier or on an assertion or lookaround) is
     * refused, and so is the class-set syntax the server cannot reproduce
     * (nested classes, `&&`, `--`, `\q{}`) and a Unicode property PCRE does not
     * define alike (see {@see UnicodeProperties}). `\p{..}` / `\P{..}` (General
     * Category, Script, Script_Extensions) and `\S` inside a class are
     * translated.
     *
     * A back reference is translated to a conditional (`(?(1)\g{1})`) so a
     * group that has not matched yet, or did not take part in the match, reads
     * as the empty string, as in ECMAScript (PCRE fails the match instead). A
     * back reference to a group that sits inside a repeated group (`*`, `+` or
     * `{..}` on the group itself or on any ancestor) is refused: ECMAScript clears a group's capture at
     * the start of every iteration of the group that holds it, PCRE keeps the
     * previous one, and no translation reproduces that. A `?` ancestor runs one
     * iteration at most, so it is fine.
     */
    public static function toPcre(string $pattern, bool $unicode = false): ?string
    {
        $out = '';
        $length = strlen($pattern);
        $inClass = false;
        $groups = $unicode ? self::captureGroups($pattern) : null;

        // What the last token was (Unicode mode only): decides whether a quantifier may follow.
        // none (start, "(" or "|"), atom, assert (^ $ \b \B), look (a lookaround group), quant, lazy (a quant and its "?").
        $previous = 'none';
        // One entry per open group: whether it is a lookaround.
        $open = [];

        for ($i = 0; $i < $length; ++$i) {
            $char = $pattern[$i];

            if ($char === '\\') {
                $kind = in_array(substr($pattern, $i + 1, 1), ['b', 'B'], true) ? 'assert' : 'atom';
                $escape = self::translateEscape($pattern, $i, $inClass, $unicode, $groups);

                if ($escape === null) {
                    return null;
                }

                $out .= $escape;
                $previous = $kind;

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
                    $previous = 'atom';

                    if (substr($pattern, $i + 1, 1) === ']') {
                        $out .= '(?!)';
                        ++$i;
                    } elseif (substr($pattern, $i + 1, 2) === '^]') {
                        $out .= '[\s\S]';
                        $i += 2;
                    } elseif ($unicode) {
                        $class = self::translateClassSet($pattern, $i, $groups);

                        if ($class === null) {
                            return null;
                        }

                        $out .= $class;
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

                    $open[] = $next === '?' && preg_match('/\G\?(?:=|!|<=|<!)/', $pattern, $m, 0, $i + 1) === 1;
                    $previous = 'none';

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

                case ')':
                    if ($unicode) {
                        if ($open === []) {
                            return null;
                        }

                        $previous = array_pop($open) ? 'look' : 'atom';
                    }

                    $out .= ')';

                    break;

                case '|':
                    $previous = 'none';
                    $out .= '|';

                    break;

                case '^':
                case '$':
                    $previous = 'assert';
                    $out .= $char;

                    break;

                case '*':
                case '+':
                case '?':
                    // A quantifier followed by "+" is possessive in PCRE and a syntax error in ECMAScript.
                    if (substr($pattern, $i + 1, 1) === '+') {
                        return null;
                    }

                    if ($unicode) {
                        if ($char === '?' && $previous === 'quant') {
                            // The lazy modifier.
                            $previous = 'lazy';
                            $out .= '?';

                            break;
                        }

                        // Only an atom takes a quantifier: not a quantifier, an assertion, a lookaround or nothing.
                        if ($previous !== 'atom') {
                            return null;
                        }

                        $previous = 'quant';
                    }

                    $out .= $char;

                    break;

                case '.':
                    $previous = 'atom';
                    $out .= '[^' . self::JS_LINE_TERMINATORS . ']';

                    break;

                case '/':
                    $previous = 'atom';
                    $out .= '\/';

                    break;

                case '{':
                    if ($unicode) {
                        if ($previous !== 'atom') {
                            return null;
                        }

                        $previous = 'quant';

                        // Under "u"/"v" a brace is only ever a quantifier: {n}, {n,} or {n,m}.
                        if (preg_match('/\G\{[0-9]+(?:,[0-9]*)?\}/', $pattern, $m, 0, $i) !== 1) {
                            return null;
                        }

                        $out .= $m[0];
                        $i += strlen($m[0]) - 1;

                        break;
                    }

                    $out .= $char;

                    break;

                case '}':
                case ']':
                    if ($unicode) {
                        return null;
                    }

                    $out .= $char;

                    break;

                default:
                    $previous = 'atom';
                    $out .= $char;
            }
        }

        return $inClass || ($unicode && $open !== []) ? null : $out;
    }

    /**
     * Translate the escape sequence that starts at `$i` (the backslash),
     * advancing `$i` to its last byte, or return null when ECMAScript and PCRE
     * read it differently and it has no translation.
     *
     * @param null|array{int, array<string, int>, list<int>} $groups the capture group count, the group numbers by name and the numbers of the groups inside a repeated group (Unicode mode only)
     */
    private static function translateEscape(string $pattern, int &$i, bool $inClass, bool $unicode, ?array $groups = null): ?string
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
                if ($inClass && $unicode && $char === 'B') {
                    return null;
                }

                return '\\' . $char;

            case 't':
            case 'n':
            case 'r':
            case 'f':
                // Without Unicode properties, PCRE reads these as ECMAScript does.
                return '\\' . $char;

            case 's':
                return $inClass ? self::JS_WHITESPACE : '[' . self::JS_WHITESPACE . ']';

            case 'S':
                // A negated set has no equivalent inside a PCRE class (a class translates it itself).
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

            case 'p':
            case 'P':
                // Unicode property escapes exist only under "u"/"v"; without them "\p" is an identity escape.
                return $unicode ? self::translateProperty($pattern, $i, $char === 'P') : null;

            case 'u':
                return self::translateUnicodeEscape($pattern, $i, $unicode);

            case 'k':
                // A named back reference, "\k<name>", reads the same in PCRE.
                if ($groups !== null) {
                    // Under "u"/"v" the name must exist (and a class cannot hold one).
                    if ($inClass || preg_match('/\G<([^>]*)>/', $pattern, $m, 0, $i + 1) !== 1 || !isset($groups[1][$m[1]])) {
                        return null;
                    }

                    if (in_array($groups[1][$m[1]], $groups[2], true)) {
                        return null;
                    }

                    $i += strlen($m[0]);

                    // Unset group: matches empty, as in ECMAScript.
                    return '(?(<' . $m[1] . '>)\k<' . $m[1] . '>)';
                }

                return substr($pattern, $i + 1, 1) === '<' ? '\k' : null;
        }

        if ($char >= '1' && $char <= '9') {
            if ($groups === null) {
                return '\\' . $char;
            }

            // Under "u"/"v" a back reference must name an existing group.
            preg_match('/\G[0-9]*/', $pattern, $m, 0, $i + 1);
            $number = (int) ($char . $m[0]);

            if ($inClass || $number > $groups[0] || in_array($number, $groups[2], true)) {
                return null;
            }

            $i += strlen($m[0]);

            // Unset group: matches empty, as in ECMAScript.
            return '(?(' . $number . ')\g{' . $number . '})';
        }

        // Any other letter or digit is either PCRE-only (\A, \z, \Q, \p, ...)
        // or an ECMAScript legacy identity escape: neither is supported.
        // (Checked as ASCII: ctype_alnum() follows the locale.)
        if (preg_match('/[A-Za-z0-9]/', $char) === 1) {
            return null;
        }

        if ($unicode) {
            // Under "u"/"v" only a syntax character (or "/") can be escaped, and
            // in a class also the reserved punctuators and "-".
            $allowed = '^$\.*+?()[]{}|/' . ($inClass ? '&-!#%,:;<=>@`~' : '');

            return str_contains($allowed, $char) ? '\\' . $char : null;
        }

        // An escaped syntax character (or "/", or a non-ASCII byte) is literal in both.
        return '\\' . $char;
    }

    /**
     * Count the capture groups, collect their names and find the groups that
     * are repeated or sit inside a repeated group.
     *
     * @return array{int, array<string, int>, list<int>} the count, the group number by name, and the numbers of the groups that are repeated or sit inside a repeated group
     */
    private static function captureGroups(string $pattern): array
    {
        $count = 0;
        $names = [];
        $repeated = [];
        // One entry per open group: its own number (0 when it does not capture) and the numbers of the groups inside it.
        $open = [];
        $length = strlen($pattern);
        $inClass = false;

        for ($i = 0; $i < $length; ++$i) {
            $char = $pattern[$i];

            if ($char === '\\') {
                ++$i;
            } elseif ($inClass) {
                $inClass = $char !== ']';
            } elseif ($char === '[') {
                $inClass = true;
            } elseif ($char === '(') {
                $number = 0;

                if (preg_match('/\G\(\?<([A-Za-z_$][A-Za-z0-9_$]*)>/', $pattern, $m, 0, $i) === 1) {
                    $number = ++$count;
                    $names[$m[1]] = $number;
                } elseif (substr($pattern, $i + 1, 1) !== '?') {
                    $number = ++$count;
                }

                $open[] = [$number, []];
            } elseif ($char === ')' && $open !== []) {
                [$number, $inside] = array_pop($open);

                // "?" runs the group once at most: nothing is carried over between iterations.
                if ($number !== 0) {
                    $inside[] = $number;
                }

                if (preg_match('/\G(?:[*+]|\{)/', $pattern, $m, 0, $i + 1) === 1) {
                    array_push($repeated, ...$inside);
                }

                if ($open !== []) {
                    array_push($open[array_key_last($open)][1], ...$inside);
                }
            }
        }

        return [$count, $names, $repeated];
    }

    /**
     * Translate a character class under the `v` flag (with `$i` on the "["),
     * advancing `$i` to its "]", or return null when the browser would reject
     * it or it uses class-set syntax with no translation (nested classes,
     * `&&`, `--`, `\q{}`).
     *
     * `\S` has no form inside a PCRE class, so a class that holds one becomes
     * an alternation of its positive items and of each negated set (a negated
     * class: the same alternation behind a negative lookahead).
     *
     * @param null|array{int, array<string, int>, list<int>} $groups
     */
    private static function translateClassSet(string $pattern, int &$i, ?array $groups): ?string
    {
        $length = strlen($pattern);
        $j = $i + 1;
        $negatedClass = substr($pattern, $j, 1) === '^';
        $items = '';
        $complements = [];

        if ($negatedClass) {
            ++$j;
        }

        while ($j < $length && $pattern[$j] !== ']') {
            $first = self::translateClassAtom($pattern, $j, $groups);

            if ($first === null) {
                return null;
            }

            if (substr($pattern, $j, 1) !== '-') {
                if ($first[2] !== null) {
                    $complements[] = $first[2];
                } else {
                    $items .= $first[0];
                }

                continue;
            }

            // A range: both ends must be single characters ("--" and an edge "-" are refused).
            ++$j;
            $last = $j < $length ? self::translateClassAtom($pattern, $j, $groups) : null;

            if ($last === null || !$first[1] || !$last[1]) {
                return null;
            }

            $items .= $first[0] . '-' . $last[0];
        }

        if ($j >= $length) {
            return null;
        }

        $i = $j;

        if ($complements === []) {
            return '[' . ($negatedClass ? '^' : '') . $items . ']';
        }

        $alternatives = $items === '' ? [] : ['[' . $items . ']'];

        foreach ($complements as $complement) {
            $alternatives[] = '[^' . $complement . ']';
        }

        $union = implode('|', $alternatives);

        return $negatedClass ? '(?:(?!' . $union . ')[\s\S])' : '(?:' . $union . ')';
    }

    /**
     * Read one class atom at `$j` (advancing it): its PCRE text, whether it is
     * a single character (a range end) rather than a set such as `\d`, and,
     * for `\S`, the body of the class it is the complement of.
     *
     * @param null|array{int, array<string, int>, list<int>} $groups
     *
     * @return null|array{string, bool, null|string}
     */
    private static function translateClassAtom(string $pattern, int &$j, ?array $groups): ?array
    {
        $char = $pattern[$j];

        if ($char === '\\') {
            $letter = substr($pattern, $j + 1, 1);

            if ($letter === 'S') {
                $j += 2;

                return ['', false, self::JS_WHITESPACE];
            }

            $escape = self::translateEscape($pattern, $j, true, true, $groups);

            if ($escape === null) {
                return null;
            }

            ++$j;

            return [$escape, !in_array($letter, ['d', 'D', 'w', 'W', 's', 'p', 'P'], true), null];
        }

        // Syntax characters need an escape in a class, and "-" only joins a range.
        if (str_contains('()[]{}/|-', $char)) {
            return null;
        }

        // A doubled punctuator is reserved (it would start a set operation).
        if (str_contains('&!#$%*+,.:;<=>?@^`~', $char) && substr($pattern, $j + 1, 1) === $char) {
            return null;
        }

        if (preg_match('/\G./su', $pattern, $m, 0, $j) !== 1) {
            $m = [$char];
        }

        $j += strlen($m[0]);

        return [$m[0] === '^' ? '\^' : $m[0], true, null];
    }

    /**
     * Translate a property escape `\p{..}` / `\P{..}` (with `$i` on the "p"
     * or "P"), advancing `$i` to its "}", or return null when it is malformed
     * or names a property PCRE does not define alike.
     */
    private static function translateProperty(string $pattern, int &$i, bool $negated): ?string
    {
        if (preg_match('/\G\{([A-Za-z_]+)(?:=([A-Za-z0-9_]+))?\}/', $pattern, $m, 0, $i + 1) !== 1) {
            return null;
        }

        $escape = UnicodeProperties::toPcre($m[1], $m[2] ?? null, $negated);

        if ($escape === null) {
            return null;
        }

        $i += strlen($m[0]);

        return $escape;
    }

    /**
     * Translate `\uXXXX` (with `$i` on the "u") to a code point, joining a
     * high and low surrogate pair into one; a lone surrogate is rejected.
     */
    private static function translateUnicodeEscape(string $pattern, int &$i, bool $unicode): ?string
    {
        if ($unicode && preg_match('/\G\{([0-9A-Fa-f]{1,8})\}/', $pattern, $m, 0, $i + 1) === 1) {
            $point = (int) hexdec($m[1]);

            if ($point > 0x10FFFF || ($point >= 0xD800 && $point <= 0xDFFF)) {
                return null;
            }

            $i += strlen($m[0]);

            return sprintf('\x{%X}', $point);
        }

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
