<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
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
        try {
            return self::translate($pattern, $unicode);
        } catch (PatternRefusal) {
            return null;
        }
    }

    /**
     * The reason {@see self::toPcre()} refuses a pattern, naming the construct
     * that failed, or null when the pattern is translated.
     */
    public static function refusal(string $pattern, bool $unicode = false): ?string
    {
        try {
            self::translate($pattern, $unicode);
        } catch (PatternRefusal $patternRefusal) {
            return $patternRefusal->getMessage();
        }

        return null;
    }

    /**
     * @throws PatternRefusal
     */
    private static function translate(string $pattern, bool $unicode): string
    {
        $out = '';
        $length = strlen($pattern);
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
                $escape = self::translateEscape($pattern, $i, false, $unicode, $groups);

                $out .= $escape;
                $previous = $kind;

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

                        $out .= $class;
                    } else {
                        $out .= self::translateClass($pattern, $i);
                    }

                    break;

                case '(':
                    $next = substr($pattern, $i + 1, 1);

                    if ($next === '*') {
                        throw new PatternRefusal('the PCRE verb "(*"');
                    }

                    $open[] = $next === '?' && preg_match('/\G\?(?:=|!|<=|<!)/', $pattern, $m, 0, $i + 1) === 1;
                    $previous = 'none';

                    if ($next === '?') {
                        // Only (?: (?= (?! (?<= (?<! and (?<name> exist in ECMAScript.
                        if (preg_match('/\G\?(?::|=|!|<[=!A-Za-z_$])/', $pattern, $m, 0, $i + 1) !== 1) {
                            throw new PatternRefusal(sprintf('the group syntax "(%s" (inline flags, atomic groups and other PCRE-only groups)', substr($pattern, $i + 1, 2)));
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
                            throw new PatternRefusal('an unmatched ")"');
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
                        throw new PatternRefusal(sprintf('the possessive quantifier "%s+"', $char));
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
                            throw new PatternRefusal(sprintf('the quantifier "%s" that follows a quantifier, an assertion, a lookaround or nothing', $char));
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
                            throw new PatternRefusal('the "{" that does not follow an atom');
                        }

                        $previous = 'quant';

                        // Under "u"/"v" a brace is only ever a quantifier: {n}, {n,} or {n,m}.
                        if (preg_match('/\G\{[0-9]+(?:,[0-9]*)?\}/', $pattern, $m, 0, $i) !== 1) {
                            throw new PatternRefusal('the "{" that is not a quantifier ({n}, {n,} or {n,m})');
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
                        throw new PatternRefusal(sprintf('the unescaped "%s"', $char));
                    }

                    $out .= $char;

                    break;

                default:
                    $previous = 'atom';
                    $out .= $char;
            }
        }

        if ($unicode && $open !== []) {
            throw new PatternRefusal('the unclosed group "("');
        }

        return $out;
    }

    /**
     * Translate the escape sequence that starts at `$i` (the backslash),
     * advancing `$i` to its last byte, or refuse it when ECMAScript and PCRE
     * read it differently and it has no translation.
     *
     * @param null|array{int, array<string, int>, list<int>} $groups the capture group count, the group numbers by name and the numbers of the groups inside a repeated group (Unicode mode only)
     *
     * @throws PatternRefusal
     */
    private static function translateEscape(string $pattern, int &$i, bool $inClass, bool $unicode, ?array $groups = null): string
    {
        if ($i + 1 >= strlen($pattern)) {
            throw new PatternRefusal('the trailing backslash');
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
                    throw new PatternRefusal('the escape "\B" inside a character class');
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
                if ($inClass) {
                    throw new PatternRefusal('the escape "\S" inside a character class');
                }

                return '[^' . self::JS_WHITESPACE . ']';

            case 'v':
                return '\x{0B}';

            case '0':
                // "\0" followed by a digit is a legacy octal escape.
                if (preg_match('/\G[0-9]/', $pattern, $m, 0, $i + 1) === 1) {
                    throw new PatternRefusal(sprintf('the legacy octal escape "\0%s"', $m[0]));
                }

                return '\x{0}';

            case 'c':
                if (preg_match('/\G[A-Za-z]/', $pattern, $m, 0, $i + 1) !== 1) {
                    throw new PatternRefusal('the control escape "\c" without a letter');
                }

                ++$i;

                return '\c' . $m[0];

            case 'x':
                if (preg_match('/\G[0-9A-Fa-f]{2}/', $pattern, $m, 0, $i + 1) !== 1) {
                    throw new PatternRefusal('the hexadecimal escape "\x" without two hex digits');
                }

                $i += 2;

                return '\x{' . $m[0] . '}';

            case 'p':
            case 'P':
                // Unicode property escapes exist only under "u"/"v"; without them "\p" is an identity escape.
                if (!$unicode) {
                    throw new PatternRefusal(sprintf('the property escape "\%s" (valid only under the v flag)', $char));
                }

                return self::translateProperty($pattern, $i, $char === 'P');

            case 'u':
                return self::translateUnicodeEscape($pattern, $i, $unicode);

            case 'k':
                // A named back reference, "\k<name>", reads the same in PCRE.
                if ($groups !== null) {
                    // Under "u"/"v" the name must exist (and a class cannot hold one).
                    if ($inClass) {
                        throw new PatternRefusal('the named back reference "\k" inside a character class');
                    }

                    if (preg_match('/\G<([^>]*)>/', $pattern, $m, 0, $i + 1) !== 1 || !isset($groups[1][$m[1]])) {
                        throw new PatternRefusal(sprintf('the back reference "\k" to a group that does not exist (%s)', preg_match('/\G<[^>]*>/', $pattern, $n, 0, $i + 1) === 1 ? $n[0] : 'no name'));
                    }

                    if (in_array($groups[1][$m[1]], $groups[2], true)) {
                        throw new PatternRefusal(sprintf('the back reference "\k<%s>" to a group inside a repeated group', $m[1]));
                    }

                    $i += strlen($m[0]);

                    // Unset group: matches empty, as in ECMAScript.
                    return '(?(<' . $m[1] . '>)\k<' . $m[1] . '>)';
                }

                if (substr($pattern, $i + 1, 1) !== '<') {
                    throw new PatternRefusal('the escape "\k" without a group name');
                }

                return '\k';
        }

        if ($char >= '1' && $char <= '9') {
            if ($groups === null) {
                return '\\' . $char;
            }

            // Under "u"/"v" a back reference must name an existing group.
            // `[0-9]*` matches the empty string, so $m[0] is always set once
            // preg_match() reports a match; the default keeps a failed match
            // (an invalid offset) out of the concatenation.
            $digits = preg_match('/\G[0-9]*/', $pattern, $m, 0, $i + 1) === 1 ? $m[0] : '';
            $number = (int) ($char . $digits);

            if ($inClass) {
                throw new PatternRefusal(sprintf('the back reference "\%d" inside a character class', $number));
            }

            if ($number > $groups[0]) {
                throw new PatternRefusal(sprintf('the back reference "\%d" to a group that does not exist', $number));
            }

            if (in_array($number, $groups[2], true)) {
                throw new PatternRefusal(sprintf('the back reference "\%d" to a group inside a repeated group', $number));
            }

            $i += strlen($digits);

            // Unset group: matches empty, as in ECMAScript.
            return '(?(' . $number . ')\g{' . $number . '})';
        }

        // Any other letter or digit is either PCRE-only (\A, \z, \Q, \p, ...)
        // or an ECMAScript legacy identity escape: neither is supported.
        // (Checked as ASCII: ctype_alnum() follows the locale.)
        if (preg_match('/[A-Za-z0-9]/', $char) === 1) {
            throw new PatternRefusal(sprintf('the escape "\%s" (PCRE-only, or a legacy identity escape)', $char));
        }

        if ($unicode) {
            // Under "u"/"v" only a syntax character (or "/") can be escaped, and
            // in a class also the reserved punctuators and "-".
            $allowed = '^$\.*+?()[]{}|/' . ($inClass ? '&-!#%,:;<=>@`~' : '');

            if (!str_contains($allowed, $char)) {
                throw new PatternRefusal(sprintf('the identity escape "\%s" (only a syntax character can be escaped)', $char));
            }

            return '\\' . $char;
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

        /** @var list<int> $repeated */
        $repeated = [];

        /**
         * One entry per open group: its own number (0 when it does not
         * capture) and the numbers of the groups inside it.
         *
         * @var list<array{int, list<int>}> $open
         */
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
                    $last = array_key_last($open);
                    $open[$last] = [$open[$last][0], [...$open[$last][1], ...$inside]];
                }
            }
        }

        return [$count, $names, $repeated];
    }

    /**
     * Translate a character class under the `v` flag (with `$i` on the "["),
     * advancing `$i` to its "]", or refuse it when the browser would reject
     * it or it uses class-set syntax with no translation (nested classes,
     * `&&`, `--`, `\q{}`).
     *
     * `\S` has no form inside a PCRE class, so a class that holds one becomes
     * an alternation of its positive items and of each negated set (a negated
     * class: the same alternation behind a negative lookahead).
     *
     * @param null|array{int, array<string, int>, list<int>} $groups
     *
     * @throws PatternRefusal
     */
    private static function translateClassSet(string $pattern, int &$i, ?array $groups): string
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

            if (substr($pattern, $j, 1) === '-') {
                throw new PatternRefusal('the class-set subtraction "--" in a character class');
            }

            $last = $j < $length && $pattern[$j] !== ']' ? self::translateClassAtom($pattern, $j, $groups) : null;

            if ($last === null || !$first[1] || !$last[1]) {
                throw new PatternRefusal('the range in a character class whose end is missing or is not a single character (a trailing "-", or a set such as "\d" as an end)');
            }

            $items .= $first[0] . '-' . $last[0];
        }

        if ($j >= $length) {
            throw new PatternRefusal('the unclosed character class "["');
        }

        $i = $j;

        return self::joinClass($items, $complements, $negatedClass);
    }

    /**
     * Translate the class that starts at `$i` (the "["), with no flag, advancing `$i`
     * to its "]". As in ECMAScript, a "[" inside it is a character.
     *
     * @throws PatternRefusal
     */
    private static function translateClass(string $pattern, int &$i): string
    {
        $length = strlen($pattern);
        $j = $i + 1;
        $negated = substr($pattern, $j, 1) === '^';
        $first = $negated ? ++$j : $j;
        $items = '';
        $complements = [];

        for (; $j < $length && $pattern[$j] !== ']'; ++$j) {
            if (substr($pattern, $j, 2) === '\S') {
                // Taken out of the class, it would make a range of what was around it.
                $after = substr($pattern, $j + 2, 2);

                if (($after !== '' && $after[0] === '-' && $after !== '-]') || ($pattern[$j - 1] === '-' && $j - 1 > $first)) {
                    throw new PatternRefusal('the escape "\S" beside a "-" in a character class');
                }

                $complements[] = self::JS_WHITESPACE;
                ++$j;

                continue;
            }

            $items .= match ($pattern[$j]) {
                '\\' => self::translateEscape($pattern, $j, true, false),
                // In PCRE a "[" may open a POSIX class, and a "^" that comes first, when
                // what was before it left the class, would negate it.
                '[', '/', '^' => '\\' . $pattern[$j],
                default => $pattern[$j],
            };
        }

        if ($j >= $length) {
            throw new PatternRefusal('the unclosed character class "["');
        }

        $i = $j;

        return self::joinClass($items, $complements, $negated);
    }

    /**
     * A class of PCRE has no place for the complement of a set, such as `\S`, so the
     * two are joined as alternatives.
     *
     * @param list<string> $complements the body of each class that is negated
     */
    private static function joinClass(string $items, array $complements, bool $negatedClass): string
    {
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
     * @return array{string, bool, null|string}
     *
     * @throws PatternRefusal
     */
    private static function translateClassAtom(string $pattern, int &$j, ?array $groups): array
    {
        $char = $pattern[$j];

        if ($char === '\\') {
            $letter = substr($pattern, $j + 1, 1);

            if ($letter === 'q') {
                throw new PatternRefusal('the class-set string escape "\q{}" in a character class');
            }

            if ($letter === 'S') {
                $j += 2;

                return ['', false, self::JS_WHITESPACE];
            }

            $escape = self::translateEscape($pattern, $j, true, true, $groups);

            ++$j;

            return [$escape, !in_array($letter, ['d', 'D', 'w', 'W', 's', 'p', 'P'], true), null];
        }

        if ($char === '[') {
            throw new PatternRefusal('the nested character class "[" in a character class');
        }

        // Syntax characters need an escape in a class, and "-" only joins a range.
        if (str_contains('()[]{}/|-', $char)) {
            throw new PatternRefusal(sprintf('the unescaped "%s" in a character class', $char));
        }

        // A doubled punctuator is reserved (it would start a set operation).
        if (str_contains('&!#$%*+,.:;<=>?@^`~', $char) && substr($pattern, $j + 1, 1) === $char) {
            throw new PatternRefusal(sprintf('the doubled punctuator "%s%s" in a character class', $char, $char));
        }

        if (preg_match('/\G./su', $pattern, $m, 0, $j) !== 1) {
            $m = [$char];
        }

        $j += strlen($m[0]);

        return [$m[0] === '^' ? '\^' : $m[0], true, null];
    }

    /**
     * Translate a property escape `\p{..}` / `\P{..}` (with `$i` on the "p"
     * or "P"), advancing `$i` to its "}", or refuse it when it is malformed
     * or names a property PCRE does not define alike.
     *
     * @throws PatternRefusal
     */
    private static function translateProperty(string $pattern, int &$i, bool $negated): string
    {
        if (preg_match('/\G\{([A-Za-z_]+)(?:=([A-Za-z0-9_]+))?\}/', $pattern, $m, 0, $i + 1) !== 1) {
            throw new PatternRefusal(sprintf('the malformed property escape "\%s"', $negated ? 'P' : 'p'));
        }

        $escape = UnicodeProperties::toPcre($m[1], $m[2] ?? null, $negated);

        if ($escape === null) {
            throw new PatternRefusal(sprintf('the Unicode property "\%s%s" (unknown, or PCRE does not define it alike)', $negated ? 'P' : 'p', $m[0]));
        }

        $i += strlen($m[0]);

        return $escape;
    }

    /**
     * Translate `\uXXXX` (with `$i` on the "u") to a code point, joining a
     * high and low surrogate pair into one; a lone surrogate is rejected.
     *
     * @throws PatternRefusal
     */
    private static function translateUnicodeEscape(string $pattern, int &$i, bool $unicode): string
    {
        if ($unicode && preg_match('/\G\{([0-9A-Fa-f]{1,8})\}/', $pattern, $m, 0, $i + 1) === 1) {
            $point = (int) hexdec($m[1]);

            if ($point > 0x10FFFF || ($point >= 0xD800 && $point <= 0xDFFF)) {
                throw new PatternRefusal(sprintf('the code point escape "\u{%s}" (beyond U+10FFFF, or a surrogate)', $m[1]));
            }

            $i += strlen($m[0]);

            return sprintf('\x{%X}', $point);
        }

        if (preg_match('/\G[0-9A-Fa-f]{4}/', $pattern, $m, 0, $i + 1) !== 1) {
            throw new PatternRefusal('the unicode escape "\u" without four hex digits');
        }

        $unit = (int) hexdec($m[0]);
        $i += 4;

        if ($unit < 0xD800 || $unit > 0xDFFF) {
            return sprintf('\x{%X}', $unit);
        }

        if ($unit > 0xDBFF || preg_match('/\G\\\u(d[c-f][0-9a-f]{2})/i', $pattern, $low, 0, $i + 1) !== 1) {
            throw new PatternRefusal(sprintf('the lone surrogate escape "\u%s"', $m[0]));
        }

        $i += 6;

        return sprintf('\x{%X}', 0x10000 + (($unit - 0xD800) << 10) + ((int) hexdec($low[1]) - 0xDC00));
    }
}
