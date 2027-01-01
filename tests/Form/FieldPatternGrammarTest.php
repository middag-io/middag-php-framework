<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form;

use InvalidArgumentException;
use Middag\Framework\Form\ConditionEvaluator;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\Validation\EcmaScriptPattern;
use Middag\Framework\Form\Validation\PatternCompiler;
use Middag\Ui\Condition\Condition;
use Middag\Ui\Shared\Enum\ConditionOperator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A field `pattern` is read by the browser with the `v` flag, so the server
 * refuses, at definition, every pattern the browser would throw on, and every
 * pattern it accepts but the server cannot read the same way (class-set
 * syntax, Unicode properties).
 *
 * The verdicts below were taken from
 * `new RegExp('^(?:' + pattern + ')$', 'v')` in Node 24.
 *
 * @internal
 */
#[CoversClass(PatternCompiler::class)]
#[CoversClass(EcmaScriptPattern::class)]
final class FieldPatternGrammarTest extends TestCase
{
    /**
     * Patterns the `v` flag accepts and the server cannot translate faithfully
     * (class-set syntax, binary properties, a back reference to a group inside
     * a repeated group).
     */
    private const array UNTRANSLATABLE = [
        '[\w&&\D]', '[\w--\d]', '[a[bc]]', '[\q{ab}]', '[a&&b]', '[a-z&&[^aeiou]]', '[a--b]',
        '\p{Alphabetic}', '\p{Emoji}', '\p{Any}', '\p{ASCII}', '[\p{L}--\p{Lu}]', '[\p{L}&&\p{Lu}]',
        // A back reference to a group inside a repeated group: ECMAScript resets the captures on every iteration.
        '(?:(a)|b){2}\1', '(?:(a)|b)+\1', '(?:(a)|b)*\1', '((a)|b)*\2', '(?:(?<n>a)|b)+\k<n>',
        '(a)*\1', '(a)+\1', '(a\1)+', '(?<n>a)*\k<n>',
    ];

    /**
     * Subjects every pattern of {@see self::behaviours()} is tried against.
     */
    private const array SUBJECTS = [
        '',
        'a',
        'b',
        'c',
        'aa',
        'aaa',
        'ab',
        'ba',
        'aab',
        'abb',
        'abba',
        'aabb',
        'aba',
        'abab',
        'x',
        'a1',
        '1',
        '123',
        '12345',
        '-',
        '_',
        ' ',
        'a b',
        "\n",
        "a\n",
        "\t",
        'ab12',
        "Jos\u{E9}",
        "JOS\u{C9}",
        'jose',
        "Jo\u{E3}o Silva",
        "\u{DC}nal",
        "\u{F1}and\u{FA}",
        "\u{3A9}mega",
        "\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}",
        "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}",
        "\u{65E5}\u{672C}\u{8A9E}",
        "\u{30AB}\u{30BF}\u{30AB}\u{30CA}",
        "\u{3072}\u{3089}\u{304C}\u{306A}",
        "\u{1F600}",
        "a\u{1F600}",
        "\u{661}\u{662}\u{663}",
        "\u{2167}",
        "\u{20AC}",
        '!',
        'a-b',
        'A',
        'Z',
        'Ab',
        'aB',
        'AbC',
    ];

    #[Test]
    #[DataProvider('verdicts')]
    public function theServerRefusesWhatTheBrowserRefusesAndWhatItCannotTranslate(string $pattern, bool $browserThrows): void
    {
        $expectRefused = $browserThrows || in_array($pattern, self::UNTRANSLATABLE, true);

        try {
            FieldFactory::text('f')->pattern($pattern);
            $refused = false;
        } catch (InvalidArgumentException) {
            $refused = true;
        }

        self::assertSame($expectRefused, $refused, sprintf('pattern %s', $pattern));
    }

    /**
     * @return iterable<string, array{string, bool}> pattern, whether the browser throws
     */
    public static function verdicts(): iterable
    {
        $table = [
            '[\w&&\D]' => false,
            '[\w--\d]' => false,
            '[a[bc]]' => false,
            '[\q{ab}]' => false,
            '[a&&b]' => false,
            '[a-z&&[^aeiou]]' => true,
            '[a--b]' => false,
            '[\p{L}]' => false,
            '[a-z-]' => true,
            '[-a]' => true,
            '[a-]' => true,
            '[a\-z]' => false,
            '\-' => true,
            'a\-b' => true,
            '[/]' => true,
            '[\/]' => false,
            '[(]' => true,
            '[)]' => true,
            '[{]' => true,
            '[}]' => true,
            '[|]' => true,
            '[a|b]' => true,
            '[(a)]' => true,
            'a{' => true,
            'a}' => true,
            '{' => true,
            '}' => true,
            'a{,3}' => true,
            'a{1,3}' => false,
            'a{2}' => false,
            'a{1,}' => false,
            'a{1,3}?' => false,
            '(a)\2' => true,
            '(a)\1' => false,
            '\1' => true,
            '(a)\10' => true,
            '(a)(b)\2' => false,
            '(?<n>a)\k<n>' => false,
            '\k<x>' => true,
            '\k' => true,
            '[a&b]' => false,
            '[&]' => false,
            '[!!]' => true,
            '[##]' => true,
            '[,,]' => true,
            '[a-b--c]' => true,
            '[\d-x]' => true,
            '[a-\d]' => true,
            '[\--a]' => false,
            '[\s-a]' => true,
            '[+*?]' => false,
            '[.]' => false,
            '[$^]' => false,
            '[a^]' => false,
            '[\^a]' => false,
            'a]' => true,
            ']' => true,
            '[\u{61}-z]' => false,
            '\u{61}' => false,
            '[\B]' => true,
            '[\b]' => false,
            '[\_]' => true,
            '[\!]' => false,
            '\_' => true,
            '\!' => true,
            '[\&]' => false,
            '[\-]' => false,
            '[\%]' => false,
            '[\"]' => true,
            '[\1]' => true,
            '(a)[\1]' => true,
            '[\k<n>]' => true,
            '()' => false,
            '[]' => false,
            '[^]' => false,
            '[^a]' => false,
            '[a\]]' => false,
            '[\\\]' => false,
            '\d+' => false,
            '^[a-z]+$' => false,
            '(a)|b' => false,
            '[é-ü]' => false,
            '[\x41-\x5A]' => false,
            '[\cA]' => false,
            '[\0]' => false,
        ];

        foreach ($table as $pattern => $throws) {
            yield $pattern => [(string) $pattern, $throws];
        }
    }

    #[Test]
    #[DataProvider('behaviours')]
    public function theServerMatchesWhatTheBrowserMatches(string $pattern, bool $browserThrows, array $browserMatches): void
    {
        try {
            $compiled = PatternCompiler::compile($pattern);
        } catch (InvalidArgumentException) {
            $compiled = null;
        }

        if ($browserThrows || in_array($pattern, self::UNTRANSLATABLE, true)) {
            self::assertNull($compiled, sprintf('pattern %s must be refused', $pattern));

            return;
        }

        self::assertNotNull($compiled, sprintf('pattern %s must be accepted', $pattern));

        foreach (self::SUBJECTS as $subject) {
            self::assertSame(
                in_array($subject, $browserMatches, true),
                preg_match($compiled, $subject) === 1,
                sprintf('pattern %s against %s', $pattern, json_encode($subject)),
            );
        }
    }

    /**
     * @return iterable<string, array{string, bool, list<string>}> pattern, whether the browser throws, the subjects it matches
     */
    public static function behaviours(): iterable
    {
        $table = [
            '\p{L}' => [false, ['a', 'b', 'c', 'x', 'A', 'Z']],
            '\P{L}' => [false, ['1', '-', '_', ' ', "\n", "\t", "\u{1F600}", "\u{2167}", "\u{20AC}", '!']],
            '\p{L}+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', "Jos\u{E9}", "JOS\u{C9}", 'jose', "\u{DC}nal", "\u{F1}and\u{FA}", "\u{3A9}mega", "\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}", "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}", "\u{65E5}\u{672C}\u{8A9E}", "\u{30AB}\u{30BF}\u{30AB}\u{30CA}", "\u{3072}\u{3089}\u{304C}\u{306A}", 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '[\p{L} ]+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', ' ', 'a b', "Jos\u{E9}", "JOS\u{C9}", 'jose', "Jo\u{E3}o Silva", "\u{DC}nal", "\u{F1}and\u{FA}", "\u{3A9}mega", "\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}", "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}", "\u{65E5}\u{672C}\u{8A9E}", "\u{30AB}\u{30BF}\u{30AB}\u{30CA}", "\u{3072}\u{3089}\u{304C}\u{306A}", 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '[\p{L}\p{N}]+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', 'a1', '1', '123', '12345', 'ab12', "Jos\u{E9}", "JOS\u{C9}", 'jose', "\u{DC}nal", "\u{F1}and\u{FA}", "\u{3A9}mega", "\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}", "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}", "\u{65E5}\u{672C}\u{8A9E}", "\u{30AB}\u{30BF}\u{30AB}\u{30CA}", "\u{3072}\u{3089}\u{304C}\u{306A}", "\u{661}\u{662}\u{663}", "\u{2167}", 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '\p{Lu}\p{Ll}+' => [false, ["Jos\u{E9}", "\u{DC}nal", "\u{3A9}mega", "\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}", "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}", 'Ab']],
            '[\p{Lu}]\p{Ll}*' => [false, ["Jos\u{E9}", "\u{DC}nal", "\u{3A9}mega", "\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}", "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}", 'A', 'Z', 'Ab']],
            '\p{Script=Latin}+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', "Jos\u{E9}", "JOS\u{C9}", 'jose', "\u{DC}nal", "\u{F1}and\u{FA}", "\u{2167}", 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '\p{sc=Latn}+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', "Jos\u{E9}", "JOS\u{C9}", 'jose', "\u{DC}nal", "\u{F1}and\u{FA}", "\u{2167}", 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '\p{scx=Latin}+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', "Jos\u{E9}", "JOS\u{C9}", 'jose', "\u{DC}nal", "\u{F1}and\u{FA}", "\u{2167}", 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '\p{Script_Extensions=Latin}+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', "Jos\u{E9}", "JOS\u{C9}", 'jose', "\u{DC}nal", "\u{F1}and\u{FA}", "\u{2167}", 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '\p{Script=Greek}+' => [false, ["\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}"]],
            '\p{Script=Cyrillic}+' => [false, ["\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}"]],
            '\p{Script=Han}+' => [false, ["\u{65E5}\u{672C}\u{8A9E}"]],
            '\p{Script=Hiragana}+' => [false, ["\u{3072}\u{3089}\u{304C}\u{306A}"]],
            '\p{Script=Katakana}+' => [false, ["\u{30AB}\u{30BF}\u{30AB}\u{30CA}"]],
            '\p{Script=Common}+' => [false, ['1', '123', '12345', '-', '_', ' ', "\n", "\t", "\u{1F600}", "\u{20AC}", '!']],
            '\p{Script=Zyyy}+' => [false, ['1', '123', '12345', '-', '_', ' ', "\n", "\t", "\u{1F600}", "\u{20AC}", '!']],
            '\p{scx=Zinh}+' => [false, []],
            '\p{scx=Hira}+' => [false, ["\u{3072}\u{3089}\u{304C}\u{306A}"]],
            '\p{gc=L}+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', "Jos\u{E9}", "JOS\u{C9}", 'jose', "\u{DC}nal", "\u{F1}and\u{FA}", "\u{3A9}mega", "\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}", "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}", "\u{65E5}\u{672C}\u{8A9E}", "\u{30AB}\u{30BF}\u{30AB}\u{30CA}", "\u{3072}\u{3089}\u{304C}\u{306A}", 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '\p{General_Category=Letter}+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', "Jos\u{E9}", "JOS\u{C9}", 'jose', "\u{DC}nal", "\u{F1}and\u{FA}", "\u{3A9}mega", "\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}", "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}", "\u{65E5}\u{672C}\u{8A9E}", "\u{30AB}\u{30BF}\u{30AB}\u{30CA}", "\u{3072}\u{3089}\u{304C}\u{306A}", 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '\p{Letter}+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', "Jos\u{E9}", "JOS\u{C9}", 'jose', "\u{DC}nal", "\u{F1}and\u{FA}", "\u{3A9}mega", "\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}", "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}", "\u{65E5}\u{672C}\u{8A9E}", "\u{30AB}\u{30BF}\u{30AB}\u{30CA}", "\u{3072}\u{3089}\u{304C}\u{306A}", 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '\p{Uppercase_Letter}' => [false, ['A', 'Z']],
            '\p{Lowercase_Letter}+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', 'jose', "\u{F1}and\u{FA}"]],
            '\p{Lt}' => [false, []],
            '\p{LC}+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', "Jos\u{E9}", "JOS\u{C9}", 'jose', "\u{DC}nal", "\u{F1}and\u{FA}", "\u{3A9}mega", "\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}", "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}", 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '\p{Cased_Letter}+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', "Jos\u{E9}", "JOS\u{C9}", 'jose', "\u{DC}nal", "\u{F1}and\u{FA}", "\u{3A9}mega", "\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}", "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}", 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '\p{Nd}+' => [false, ['1', '123', '12345', "\u{661}\u{662}\u{663}"]],
            '\p{N}+' => [false, ['1', '123', '12345', "\u{661}\u{662}\u{663}", "\u{2167}"]],
            '\p{Nl}' => [false, ["\u{2167}"]],
            '\p{P}' => [false, ['-', '_', '!']],
            '\p{S}+' => [false, ["\u{1F600}", "\u{20AC}"]],
            '\p{Sc}' => [false, ["\u{20AC}"]],
            '\p{Z}' => [false, [' ']],
            '\p{Zs}' => [false, [' ']],
            '\p{M}' => [false, []],
            '\p{C}' => [false, ["\n", "\t"]],
            '\p{Cc}' => [false, ["\n", "\t"]],
            '\p{Cn}' => [false, []],
            '\p{digit}+' => [false, ['1', '123', '12345', "\u{661}\u{662}\u{663}"]],
            '\p{punct}' => [false, ['-', '_', '!']],
            '\p{cntrl}' => [false, ["\n", "\t"]],
            '\p{Combining_Mark}' => [false, []],
            '[\P{L}]+' => [false, ['1', '123', '12345', '-', '_', ' ', "\n", "\t", "\u{1F600}", "\u{661}\u{662}\u{663}", "\u{2167}", "\u{20AC}", '!']],
            '[^\p{L}]+' => [false, ['1', '123', '12345', '-', '_', ' ', "\n", "\t", "\u{1F600}", "\u{661}\u{662}\u{663}", "\u{2167}", "\u{20AC}", '!']],
            '[^\P{L}]+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', "Jos\u{E9}", "JOS\u{C9}", 'jose', "\u{DC}nal", "\u{F1}and\u{FA}", "\u{3A9}mega", "\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}", "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}", "\u{65E5}\u{672C}\u{8A9E}", "\u{30AB}\u{30BF}\u{30AB}\u{30CA}", "\u{3072}\u{3089}\u{304C}\u{306A}", 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '[\p{L}\d]+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', 'a1', '1', '123', '12345', 'ab12', "Jos\u{E9}", "JOS\u{C9}", 'jose', "\u{DC}nal", "\u{F1}and\u{FA}", "\u{3A9}mega", "\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}", "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}", "\u{65E5}\u{672C}\u{8A9E}", "\u{30AB}\u{30BF}\u{30AB}\u{30CA}", "\u{3072}\u{3089}\u{304C}\u{306A}", 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '[a-c\p{Nd}]+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'a1', '1', '123', '12345', 'ab12', "\u{661}\u{662}\u{663}"]],
            '[\p{Lu}\p{Ll}]+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', "Jos\u{E9}", "JOS\u{C9}", 'jose', "\u{DC}nal", "\u{F1}and\u{FA}", "\u{3A9}mega", "\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}", "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}", 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '\P{Lu}+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', 'a1', '1', '123', '12345', '-', '_', ' ', 'a b', "\n", "a\n", "\t", 'ab12', 'jose', "\u{F1}and\u{FA}", "\u{65E5}\u{672C}\u{8A9E}", "\u{30AB}\u{30BF}\u{30AB}\u{30CA}", "\u{3072}\u{3089}\u{304C}\u{306A}", "\u{1F600}", "a\u{1F600}", "\u{661}\u{662}\u{663}", "\u{2167}", "\u{20AC}", '!', 'a-b']],
            '[\S]' => [false, ['a', 'b', 'c', 'x', '1', '-', '_', "\u{1F600}", "\u{2167}", "\u{20AC}", '!', 'A', 'Z']],
            '[\S]+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', 'a1', '1', '123', '12345', '-', '_', 'ab12', "Jos\u{E9}", "JOS\u{C9}", 'jose', "\u{DC}nal", "\u{F1}and\u{FA}", "\u{3A9}mega", "\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}", "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}", "\u{65E5}\u{672C}\u{8A9E}", "\u{30AB}\u{30BF}\u{30AB}\u{30CA}", "\u{3072}\u{3089}\u{304C}\u{306A}", "\u{1F600}", "a\u{1F600}", "\u{661}\u{662}\u{663}", "\u{2167}", "\u{20AC}", '!', 'a-b', 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '[\Sa]' => [false, ['a', 'b', 'c', 'x', '1', '-', '_', "\u{1F600}", "\u{2167}", "\u{20AC}", '!', 'A', 'Z']],
            '[a\S]+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', 'a1', '1', '123', '12345', '-', '_', 'ab12', "Jos\u{E9}", "JOS\u{C9}", 'jose', "\u{DC}nal", "\u{F1}and\u{FA}", "\u{3A9}mega", "\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}", "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}", "\u{65E5}\u{672C}\u{8A9E}", "\u{30AB}\u{30BF}\u{30AB}\u{30CA}", "\u{3072}\u{3089}\u{304C}\u{306A}", "\u{1F600}", "a\u{1F600}", "\u{661}\u{662}\u{663}", "\u{2167}", "\u{20AC}", '!', 'a-b', 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '[^\S]' => [false, [' ', "\n", "\t"]],
            '[^\S]+' => [false, [' ', "\n", "\t"]],
            '[^\S\d]' => [false, [' ', "\n", "\t"]],
            '[\S\s]' => [false, ['a', 'b', 'c', 'x', '1', '-', '_', ' ', "\n", "\t", "\u{1F600}", "\u{2167}", "\u{20AC}", '!', 'A', 'Z']],
            '[\S\D]+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', 'a1', '1', '123', '12345', '-', '_', ' ', 'a b', "\n", "a\n", "\t", 'ab12', "Jos\u{E9}", "JOS\u{C9}", 'jose', "Jo\u{E3}o Silva", "\u{DC}nal", "\u{F1}and\u{FA}", "\u{3A9}mega", "\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}", "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}", "\u{65E5}\u{672C}\u{8A9E}", "\u{30AB}\u{30BF}\u{30AB}\u{30CA}", "\u{3072}\u{3089}\u{304C}\u{306A}", "\u{1F600}", "a\u{1F600}", "\u{661}\u{662}\u{663}", "\u{2167}", "\u{20AC}", '!', 'a-b', 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '[^\S\s]' => [false, []],
            '[\Sb-c]+' => [false, ['a', 'b', 'c', 'aa', 'aaa', 'ab', 'ba', 'aab', 'abb', 'abba', 'aabb', 'aba', 'abab', 'x', 'a1', '1', '123', '12345', '-', '_', 'ab12', "Jos\u{E9}", "JOS\u{C9}", 'jose', "\u{DC}nal", "\u{F1}and\u{FA}", "\u{3A9}mega", "\u{395}\u{3BB}\u{3BB}\u{3AC}\u{3B4}\u{3B1}", "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}", "\u{65E5}\u{672C}\u{8A9E}", "\u{30AB}\u{30BF}\u{30AB}\u{30CA}", "\u{3072}\u{3089}\u{304C}\u{306A}", "\u{1F600}", "a\u{1F600}", "\u{661}\u{662}\u{663}", "\u{2167}", "\u{20AC}", '!', 'a-b', 'A', 'Z', 'Ab', 'aB', 'AbC']],
            '[^a\S]' => [false, [' ', "\n", "\t"]],
            '\p{Alphabetic}' => [false, ['a', 'b', 'c', 'x', "\u{2167}", 'A', 'Z']],
            '\p{Emoji}' => [false, ['1', "\u{1F600}"]],
            '\p{Any}' => [false, ['a', 'b', 'c', 'x', '1', '-', '_', ' ', "\n", "\t", "\u{1F600}", "\u{2167}", "\u{20AC}", '!', 'A', 'Z']],
            '\p{ASCII}' => [false, ['a', 'b', 'c', 'x', '1', '-', '_', ' ', "\n", "\t", '!', 'A', 'Z']],
            '\p{Latin}' => [true, []],
            '\p{Script=latin}' => [true, []],
            '\p{script=Latin}' => [true, []],
            '\p{Script=Foo}' => [true, []],
            '\p{Script=Katakana_Or_Hiragana}' => [true, []],
            '\p{gc=Nope}' => [true, []],
            '\p{L' => [true, []],
            '\p{}' => [true, []],
            '\p' => [true, []],
            '\p{Script}' => [true, []],
            '\p{Script=}' => [true, []],
            '\p{gc}' => [true, []],
            '[\p{L}-z]' => [true, []],
            '[a-\p{L}]' => [true, []],
            '[\p{L}--\p{Lu}]' => [false, ['a', 'b', 'c', 'x']],
            '[\p{L}&&\p{Lu}]' => [false, ['A', 'Z']],
            'a{2}+' => [true, []],
            'a{2,}+' => [true, []],
            'a{2,3}+' => [true, []],
            'a{2}*' => [true, []],
            'a{2}??' => [true, []],
            'a{2}?' => [false, ['aa']],
            'a{2}{3}' => [true, []],
            'a*?' => [false, ['', 'a', 'aa', 'aaa']],
            'a+?' => [false, ['a', 'aa', 'aaa']],
            'a+??' => [true, []],
            'a**' => [true, []],
            'a*+' => [true, []],
            'a++' => [true, []],
            'a?+' => [true, []],
            'a??' => [false, ['', 'a']],
            'a?*' => [true, []],
            '(?=a)*' => [true, []],
            '(?=a)+' => [true, []],
            '(?=a)?a' => [true, []],
            '(?=a){2}' => [true, []],
            '(?!a)+' => [true, []],
            '(?!a)*' => [true, []],
            '(?<=a)?' => [true, []],
            '(?<!a)*' => [true, []],
            '(?<=a){1,2}b' => [true, []],
            '(?=a)a' => [false, ['a']],
            '(?<=a)b' => [false, []],
            '(?!a)b' => [false, ['b']],
            '^*' => [true, []],
            '$+' => [true, []],
            '\b+' => [true, []],
            '\B*' => [true, []],
            '^a' => [false, ['a']],
            'a$' => [false, ['a']],
            '(?:a)*' => [false, ['', 'a', 'aa', 'aaa']],
            '(?:a)+?' => [false, ['a', 'aa', 'aaa']],
            '(a){2}' => [false, ['aa']],
            '(a)+?' => [false, ['a', 'aa', 'aaa']],
            '(a)*+' => [true, []],
            '+a' => [true, []],
            '?a' => [true, []],
            '*a' => [true, []],
            '{2}' => [true, []],
            'a|*' => [true, []],
            '(*a)' => [true, []],
            '(?:)*' => [false, ['']],
            '(|a)*' => [false, ['', 'a', 'aa', 'aaa']],
            '\1(a)' => [false, ['a']],
            '(a)|\1b' => [false, ['a', 'b']],
            '(?:(a)|b)\1' => [false, ['b', 'aa']],
            '\k<n>(?<n>a)' => [false, ['a']],
            '(?<n>a)|\k<n>b' => [false, ['a', 'b']],
            '(?:(a)|b){2}\1' => [false, ['aaa', 'ab']],
            '(?:(a)|b)+\1' => [false, ['b', 'aa', 'aaa', 'ab', 'aab', 'abb', 'aabb', 'abab']],
            '(?:(a)|b)*\1' => [false, ['', 'b', 'aa', 'aaa', 'ab', 'aab', 'abb', 'aabb', 'abab']],
            '(?:(a)|b)?\1' => [false, ['', 'b', 'aa']],
            '((a)|b)*\2' => [false, ['', 'b', 'aa', 'aaa', 'ab', 'aab', 'abb', 'aabb', 'abab']],
            '((a)|b)?\2' => [false, ['', 'b', 'aa']],
            '((a)|b)\2' => [false, ['b', 'aa']],
            '(a)*\1' => [false, ['', 'aa', 'aaa']],
            '(a)+\1' => [false, ['aa', 'aaa']],
            '(a)\1' => [false, ['aa']],
            '(a)\1+' => [false, ['aa', 'aaa']],
            '(a)(?:\1)*' => [false, ['a', 'aa', 'aaa']],
            '(a)?\1' => [false, ['', 'aa']],
            '(a?)\1' => [false, ['', 'aa']],
            '(a)|b\1' => [false, ['a', 'b']],
            '(?=(a))\1' => [false, ['a']],
            '(?!(a))\1' => [false, ['']],
            '(a\1)' => [false, ['a']],
            '(a\1)+' => [false, ['a', 'aa', 'aaa']],
            '(?<n>a\k<n>)' => [false, ['a']],
            '(\1a)' => [false, ['a']],
            '(?:(?<n>a)|b)+\k<n>' => [false, ['b', 'aa', 'aaa', 'ab', 'aab', 'abb', 'aabb', 'abab']],
            '(?:(?<n>a)|b)?\k<n>' => [false, ['', 'b', 'aa']],
            '(?:(?<n>a)|b)\k<n>' => [false, ['b', 'aa']],
            '(?<n>a)*\k<n>' => [false, ['', 'aa', 'aaa']],
            '(?<n>a)\k<n>' => [false, ['aa']],
            '\k<n>' => [true, []],
            '(?<n>a)\k<m>' => [true, []],
            '(a)(b)(c)(d)(e)(f)(g)(h)(i)(j)\10' => [false, []],
            '\2(a)(b)' => [false, ['ab']],
            '(a)\1b|c\1' => [false, ['c', 'aab']],
        ];

        foreach ($table as $pattern => [$throws, $matches]) {
            yield $pattern => [(string) $pattern, $throws, $matches];
        }
    }

    #[Test]
    public function aConditionHasTheSameGrammar(): void
    {
        $evaluator = new ConditionEvaluator();

        // Valid with no flag (legacy syntax), and refused by the browser under "v".
        foreach (['a{' => 'a{', '[a-z-]' => 'ab-c', 'a{,3}' => 'a{,3}', '[/]' => '/', '\-' => '-', '(a)\2' => "a\2"] as $pattern => $value) {
            self::assertNull(EcmaScriptPattern::toPcre($pattern), $pattern);
            self::assertFalse($evaluator->evaluate(new Condition('f', ConditionOperator::Matches, $pattern, Condition::KIND_VISIBLE_WHEN), ['f' => $value]), $pattern);
        }

        $condition = new Condition('f', ConditionOperator::Matches, '^[a-z\-]+$', Condition::KIND_VISIBLE_WHEN);

        self::assertTrue($evaluator->evaluate($condition, ['f' => 'ab-c']));
        self::assertFalse($evaluator->evaluate($condition, ['f' => 'ab_c']));
    }

    #[Test]
    public function acceptedPatternsStillMatch(): void
    {
        self::assertMatchesRegularExpression(PatternCompiler::compile('^[\--a]+$'), '-.0A');
        self::assertMatchesRegularExpression(PatternCompiler::compile('(?<n>a)\k<n>b{2,3}'), 'aabb');
        self::assertMatchesRegularExpression(PatternCompiler::compile('(a)(b)\2\1'), 'abba');
        self::assertDoesNotMatchRegularExpression(PatternCompiler::compile('[\d&]+'), 'a');
    }
}
