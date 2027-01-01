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
use Middag\Ui\Condition\Condition;
use Middag\Ui\Shared\Enum\ConditionOperator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Exercises every ConditionOperator arm of the evaluator against a set of form
 * values.
 *
 * @internal
 */
#[CoversClass(ConditionEvaluator::class)]
final class ConditionEvaluatorTest extends TestCase
{
    private ConditionEvaluator $evaluator;

    protected function setUp(): void
    {
        $this->evaluator = new ConditionEvaluator();
    }

    #[Test]
    public function equalityComparesTheValues(): void
    {
        self::assertTrue($this->eval(ConditionOperator::Eq, 'status', 'open', ['status' => 'open']));
        self::assertFalse($this->eval(ConditionOperator::Eq, 'status', 'open', ['status' => 'closed']));
    }

    #[Test]
    public function inequalityIsTheNegation(): void
    {
        self::assertTrue($this->eval(ConditionOperator::Neq, 'status', 'open', ['status' => 'closed']));
        self::assertFalse($this->eval(ConditionOperator::Neq, 'status', 'open', ['status' => 'open']));
    }

    #[Test]
    public function inChecksSetMembership(): void
    {
        self::assertTrue($this->eval(ConditionOperator::In, 'role', ['admin', 'editor'], ['role' => 'editor']));
        self::assertFalse($this->eval(ConditionOperator::In, 'role', ['admin', 'editor'], ['role' => 'guest']));
        // Non-array condition value can never be satisfied.
        self::assertFalse($this->eval(ConditionOperator::In, 'role', 'admin', ['role' => 'admin']));
    }

    #[Test]
    public function notInIsTheComplementOfIn(): void
    {
        self::assertTrue($this->eval(ConditionOperator::NotIn, 'role', ['admin'], ['role' => 'guest']));
        self::assertFalse($this->eval(ConditionOperator::NotIn, 'role', ['admin'], ['role' => 'admin']));
        // Non-array condition value: also unsatisfiable.
        self::assertFalse($this->eval(ConditionOperator::NotIn, 'role', 'admin', ['role' => 'guest']));
    }

    /**
     * @param array<string, mixed> $values
     */
    #[Test]
    #[DataProvider('textComparisons')]
    public function equalityIsOfTheText(mixed $expected, array $values, bool $same): void
    {
        self::assertSame($same, $this->eval(ConditionOperator::Eq, 'v', $expected, $values));
        self::assertSame(!$same, $this->eval(ConditionOperator::Neq, 'v', $expected, $values));
        self::assertSame($same, $this->eval(ConditionOperator::In, 'v', ['other', $expected], $values));
        self::assertSame(!$same, $this->eval(ConditionOperator::NotIn, 'v', ['other', $expected], $values));
    }

    /** @return iterable<string, array{mixed, array<string, mixed>, bool}> */
    public static function textComparisons(): iterable
    {
        yield 'a number and its text' => ['18', ['v' => 18], true];

        yield 'a text and its number' => [18, ['v' => '18'], true];

        yield 'another number' => ['17', ['v' => 18], false];

        yield 'text is not read as a number' => ['18.0', ['v' => 18], false];

        yield 'a checked box' => [true, ['v' => true], true];

        yield 'a checked box and the text of the screen' => ['true', ['v' => true], true];

        yield 'an unchecked box is not a checked one' => [true, ['v' => false], false];

        yield 'an empty text' => ['', ['v' => ''], true];

        yield 'nothing is not an empty text, as on the screen' => ['', ['v' => null], false];

        yield 'a missing field' => ['', [], false];

        yield 'a missing field and a value' => ['a', [], false];

        yield 'zero is not empty' => ['', ['v' => 0], false];

        yield 'a list with one entry' => ['a', ['v' => ['a']], true];

        yield 'a list with two entries' => ['a', ['v' => ['a', 'b']], false];

        yield 'a value with no text' => ['a', ['v' => new stdClass()], false];
    }

    /**
     * @param array<string, mixed> $values
     */
    #[Test]
    #[DataProvider('numberComparisons')]
    public function aComparisonIsOfNumbersAndNothingIsNotZero(ConditionOperator $operator, mixed $expected, array $values, bool $holds): void
    {
        self::assertSame($holds, $this->eval($operator, 'age', $expected, $values));
    }

    /** @return iterable<string, array{ConditionOperator, mixed, array<string, mixed>, bool}> */
    public static function numberComparisons(): iterable
    {
        yield 'two texts' => [ConditionOperator::Lt, '18', ['age' => '9'], true];

        yield 'a text and a number' => [ConditionOperator::Gte, '18', ['age' => 18], true];

        yield 'null is not under 18' => [ConditionOperator::Lt, 18, ['age' => null], false];

        yield 'missing is not under 18' => [ConditionOperator::Lte, 18, [], false];

        yield 'a word is not over 18' => [ConditionOperator::Gt, 18, ['age' => 'abc'], false];

        yield 'a list is not over 18' => [ConditionOperator::Gt, 18, ['age' => [20]], false];

        yield 'a date is not a number' => [ConditionOperator::Gt, '2026-01-01', ['age' => '2026-02-01'], false];
    }

    #[Test]
    public function numericComparisons(): void
    {
        self::assertTrue($this->eval(ConditionOperator::Gt, 'age', 18, ['age' => 21]));
        self::assertFalse($this->eval(ConditionOperator::Gt, 'age', 18, ['age' => 18]));

        self::assertTrue($this->eval(ConditionOperator::Gte, 'age', 18, ['age' => 18]));
        self::assertFalse($this->eval(ConditionOperator::Gte, 'age', 18, ['age' => 17]));

        self::assertTrue($this->eval(ConditionOperator::Lt, 'age', 18, ['age' => 17]));
        self::assertFalse($this->eval(ConditionOperator::Lt, 'age', 18, ['age' => 18]));

        self::assertTrue($this->eval(ConditionOperator::Lte, 'age', 18, ['age' => 18]));
        self::assertFalse($this->eval(ConditionOperator::Lte, 'age', 18, ['age' => 19]));
    }

    #[Test]
    public function truthyAndFalsy(): void
    {
        self::assertTrue($this->eval(ConditionOperator::Truthy, 'agree', null, ['agree' => '1']));
        self::assertFalse($this->eval(ConditionOperator::Truthy, 'agree', null, ['agree' => '']));

        self::assertTrue($this->eval(ConditionOperator::Falsy, 'agree', null, ['agree' => 0]));
        self::assertFalse($this->eval(ConditionOperator::Falsy, 'agree', null, ['agree' => 'yes']));
    }

    /**
     * Falsy is null, false, 0, '0', '' and []; everything else is truthy.
     *
     * @param array<string, mixed> $values
     */
    #[Test]
    #[DataProvider('truthinessCases')]
    public function truthinessFollowsTheServerSemantics(array $values, bool $truthy): void
    {
        self::assertSame($truthy, $this->eval(ConditionOperator::Truthy, 'v', null, $values));
        self::assertSame(!$truthy, $this->eval(ConditionOperator::Falsy, 'v', null, $values));
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function truthinessCases(): iterable
    {
        yield 'missing' => [[], false];

        yield 'null' => [['v' => null], false];

        yield 'false' => [['v' => false], false];

        yield 'int 0' => [['v' => 0], false];

        yield 'string 0' => [['v' => '0'], false];

        yield 'empty string' => [['v' => ''], false];

        yield 'empty array' => [['v' => []], false];

        yield 'true' => [['v' => true], true];

        yield 'int 1' => [['v' => 1], true];

        yield 'string 1' => [['v' => '1'], true];

        yield 'string false' => [['v' => 'false'], true];

        yield 'string 0.0' => [['v' => '0.0'], true];

        yield 'space' => [['v' => ' '], true];

        yield 'non-empty array' => [['v' => [0]], true];
    }

    #[Test]
    public function existsRequiresPresentNonNullKey(): void
    {
        self::assertTrue($this->eval(ConditionOperator::Exists, 'note', null, ['note' => '']));
        self::assertFalse($this->eval(ConditionOperator::Exists, 'note', null, ['note' => null]));
        self::assertFalse($this->eval(ConditionOperator::Exists, 'note', null, []));
    }

    #[Test]
    public function emptyMatchesMissingNullBlankOrEmptyArray(): void
    {
        self::assertTrue($this->eval(ConditionOperator::Empty, 'note', null, []));
        self::assertTrue($this->eval(ConditionOperator::Empty, 'note', null, ['note' => null]));
        self::assertTrue($this->eval(ConditionOperator::Empty, 'note', null, ['note' => '']));
        self::assertTrue($this->eval(ConditionOperator::Empty, 'note', null, ['note' => []]));
        self::assertFalse($this->eval(ConditionOperator::Empty, 'note', null, ['note' => 'x']));
    }

    #[Test]
    public function falsyScalarsAreNotEmpty(): void
    {
        // Empty is narrower than falsy: 0, '0' and false are values.
        self::assertFalse($this->eval(ConditionOperator::Empty, 'note', null, ['note' => 0]));
        self::assertFalse($this->eval(ConditionOperator::Empty, 'note', null, ['note' => '0']));
        self::assertFalse($this->eval(ConditionOperator::Empty, 'note', null, ['note' => false]));
    }

    #[Test]
    public function matchesTakesAPatternWithoutDelimiters(): void
    {
        self::assertTrue($this->eval(ConditionOperator::Matches, 'code', '^AB\d+$', ['code' => 'AB123']));
        self::assertFalse($this->eval(ConditionOperator::Matches, 'code', '^AB\d+$', ['code' => 'XY123']));
        // Unanchored, like RegExp.prototype.test().
        self::assertTrue($this->eval(ConditionOperator::Matches, 'code', 'B1', ['code' => 'AB123']));
        // No flags: matching is case-sensitive.
        self::assertFalse($this->eval(ConditionOperator::Matches, 'code', '^ab', ['code' => 'AB123']));
        // Non-string actual value never matches.
        self::assertFalse($this->eval(ConditionOperator::Matches, 'code', '^\d+$', ['code' => 123]));
        // Non-string pattern never matches.
        self::assertFalse($this->eval(ConditionOperator::Matches, 'code', 123, ['code' => '123']));
    }

    #[Test]
    public function matchesTreatsADelimitedValueAsALiteralPattern(): void
    {
        // The value is not a PHP pattern: "/^AB$/" looks for the slashes too.
        self::assertFalse($this->eval(ConditionOperator::Matches, 'code', '/^AB$/', ['code' => 'AB']));
        self::assertTrue($this->eval(ConditionOperator::Matches, 'code', '/AB/', ['code' => 'x/AB/y']));
    }

    #[Test]
    public function matchesAcceptsAnUnescapedSlash(): void
    {
        self::assertTrue($this->eval(ConditionOperator::Matches, 'date', '^\d{2}/\d{2}$', ['date' => '12/31']));
        self::assertFalse($this->eval(ConditionOperator::Matches, 'date', '^\d{2}/\d{2}$', ['date' => '12-31']));
        self::assertTrue($this->eval(ConditionOperator::Matches, 'path', '^/a/b/$', ['path' => '/a/b/']));
    }

    #[Test]
    public function matchesKeepsAnAlreadyEscapedSlash(): void
    {
        self::assertTrue($this->eval(ConditionOperator::Matches, 'date', '^\d{2}\/\d{2}$', ['date' => '12/31']));
        self::assertFalse($this->eval(ConditionOperator::Matches, 'date', '^\d{2}\/\d{2}$', ['date' => '12\/31']));
        // An escaped backslash followed by a slash: a literal "\" then a "/".
        self::assertTrue($this->eval(ConditionOperator::Matches, 'path', '^a\\\/b$', ['path' => 'a\/b']));
        // Inside a character class the slash needs its escape, as in the browser.
        self::assertTrue($this->eval(ConditionOperator::Matches, 'path', '^[\/x]+$', ['path' => '/x/']));
        self::assertFalse($this->eval(ConditionOperator::Matches, 'path', '^[/x]+$', ['path' => '/x/']));
    }

    #[Test]
    public function matchesWorksByCodePoint(): void
    {
        self::assertTrue($this->eval(ConditionOperator::Matches, 'name', '^.{4}$', ['name' => 'maçã']));
        self::assertTrue($this->eval(ConditionOperator::Matches, 'name', '^coração azul$', ['name' => 'coração azul']));
        self::assertTrue($this->eval(ConditionOperator::Matches, 'name', '^[à-ú]+$', ['name' => 'éí']));
        // $ matches only at the very end, as in ECMAScript.
        self::assertFalse($this->eval(ConditionOperator::Matches, 'name', '^abc$', ['name' => "abc\n"]));
    }

    #[Test]
    #[DataProvider('invalidPatterns')]
    public function anInvalidPatternIsFalseWithoutAWarning(string $pattern): void
    {
        $warnings = [];
        set_error_handler(static function (int $errno, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $result = $this->eval(ConditionOperator::Matches, 'code', $pattern, ['code' => 'AB(']);
        } finally {
            restore_error_handler();
        }

        self::assertFalse($result);
        self::assertSame([], $warnings);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidPatterns(): iterable
    {
        yield 'unclosed group' => ['AB('];

        yield 'unclosed class' => ['[a-'];

        yield 'dangling quantifier' => ['*a'];

        yield 'trailing backslash' => ['AB\\'];

        yield 'trailing backslash in a class' => ['[a\\'];

        yield 'unclosed class after a range' => ['[a-z'];
    }

    #[Test]
    #[DataProvider('ecmascriptSemantics')]
    public function matchesFollowsTheVFlagOfEcmascript(string $pattern, string $subject, bool $expected): void
    {
        self::assertSame($expected, $this->eval(ConditionOperator::Matches, 'f', $pattern, ['f' => $subject]));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function ecmascriptSemantics(): iterable
    {
        // \w, \d and \b are ASCII-only, also with the v flag.
        yield '\w is ASCII' => ['^\w+$', 'café', false];

        yield '\w ASCII word' => ['^\w+$', 'Jose_1', true];

        yield '\d is ASCII' => ['^\d+$', "\u{663}", false];

        yield '\d in a class is ASCII' => ['^[\d]+$', "\u{663}", false];

        yield '\b is ASCII' => ['\bé', 'é', false];

        // \s and \S use the ECMAScript whitespace set.
        yield '\s matches NBSP' => ['^\s$', "\u{A0}", true];

        yield '\s matches U+3000' => ['^\s$', "\u{3000}", true];

        yield '\s in a class matches U+FEFF' => ['^[a\s]$', "\u{FEFF}", true];

        yield '\S rejects NBSP' => ['^\S$', "\u{A0}", false];

        yield '\v is vertical tab only' => ['^\v$', "\n", false];

        // . excludes every ECMAScript line terminator.
        yield 'dot skips CR' => ['^.$', "\r", false];

        yield 'dot skips U+2028' => ['^.$', "\u{2028}", false];

        yield 'dot matches a letter' => ['^.$', 'é', true];

        // \uXXXX is a code point; a surrogate pair is one code point.
        yield 'A' => ['^A$', 'A', true];

        yield 'é' => ['^café$', 'café', true];

        yield '\u in a class' => ['^[à-ú]+$', 'éí', true];

        yield 'surrogate pair' => ['^😀$', "\u{1F600}", true];

        yield 'lone surrogate' => ['\uD83D', "\u{1F600}", false];

        yield '\xHH' => ['^\x41$', 'A', true];

        yield '\0' => ['^a\0$', "a\0", true];

        // [] never matches; [^] matches any character, line terminators included.
        yield 'empty class' => ['a[]', 'a]', false];

        yield 'negated empty class' => ['^a[^]$', "a\n", true];

        // An escaped "[" inside a class is literal, not a POSIX class.
        yield 'bracket in a class' => ['^[\[:a]+$', ':[a', true];

        // A character is one code point, and a property names a letter of any alphabet.
        yield 'an emoji is one character' => ['^.$', "\u{1F44D}", true];

        yield 'an emoji is not two characters' => ['^..$', "\u{1F44D}", false];

        yield 'an emoji of two code points is two characters' => ['^..$', "\u{1F44D}\u{1F3FD}", true];

        yield 'property' => ['^\p{L}+$', 'João', true];

        yield 'property with no letter' => ['\p{L}', '12', false];

        yield 'braced code point' => ['^\u{1F44D}$', "\u{1F44D}", true];

        yield 'groups and lookarounds' => ['^(?:a)(?=b)(?!c)b(?<n>d)\k<n>(?<=d)$', 'abdd', true];

        yield 'lazy quantifier' => ['^a+?$', 'aa', true];

        yield 'control escape' => ['^\cJ$', "\n", true];

        yield 'escaped syntax' => ['^\.\*\$$', '.*$', true];
    }

    #[Test]
    #[DataProvider('pcreOnlyPatterns')]
    public function pcreOnlySyntaxNeverMatches(string $pattern, string $subject): void
    {
        self::assertFalse($this->eval(ConditionOperator::Matches, 'f', $pattern, ['f' => $subject]));
    }

    /** @return iterable<string, array{string, string}> */
    public static function pcreOnlyPatterns(): iterable
    {
        yield 'inline flag' => ['(?i)abc', 'ABC'];

        yield 'scoped inline flag' => ['(?i:abc)', 'ABC'];

        yield 'atomic group' => ['(?>a)', 'a'];

        yield 'verb' => ['(*UTF)a', 'a'];

        yield 'quoting' => ['\Q/\E', '/'];

        yield 'start anchor' => ['\Aa', 'a'];

        yield 'end anchor' => ['a\z', 'a'];

        yield 'braced hex' => ['\x{41}', 'A'];

        yield 'possessive' => ['^a++$', 'aa'];

        yield 'legacy octal' => ['\01', "\1"];
    }

    /**
     * What `new RegExp(pattern, 'v').test(value)` says, run in Node 24. `\S` inside a class
     * was refused, so a condition with `[\s\S]` never held on the server.
     */
    #[Test]
    public function aSetThatIsNotASpaceIsReadInsideAClassAsTheScreenDoes(): void
    {
        $values = ['^', ']', 'a', 'ab', ' ', "\n", "a\nb", 'a b', "\u{A0}", "\u{FEFF}", "\u{85}", '-', '/', '[', '', " \t", "\r\n", "\u{E9}"];
        $holds = [
            '^[\s\S]+$' => ['^', ']', 'a', 'ab', ' ', "\n", "a\nb", 'a b', "\u{A0}", "\u{FEFF}", "\u{85}", '-', '/', '[', " \t", "\r\n", "\u{E9}"],
            '^[\S^]$' => ['a', "\u{85}", '-', '/', '[', '^', ']', "\u{E9}"],
            '^[^^\S]$' => [' ', "\n", "\u{A0}", "\u{FEFF}"],
            '^[^\S^]$' => [' ', "\n", "\u{A0}", "\u{FEFF}"],
            '^[\S]+$' => ['^', ']', 'a', 'ab', "\u{85}", '-', '/', '[', "\u{E9}"],
            '^[^\S]+$' => [' ', "\n", "\u{A0}", "\u{FEFF}", " \t", "\r\n"],
            '^[a\S]$' => ['^', ']', 'a', "\u{85}", '-', '/', '[', "\u{E9}"],
            '^[\S\n]+$' => ['^', ']', 'a', 'ab', "\n", "a\nb", "\u{85}", '-', '/', '[', "\u{E9}"],
            '^[^\S\n]+$' => [' ', "\u{A0}", "\u{FEFF}", " \t"],
            '^[^a\S]$' => [' ', "\n", "\u{A0}", "\u{FEFF}"],
            '[\S\-]' => ['^', ']', 'a', 'ab', "a\nb", 'a b', "\u{85}", '-', '/', '[', "\u{E9}"],
            '^[\-\S]$' => ['^', ']', 'a', "\u{85}", '-', '/', '[', "\u{E9}"],
            '^[\s\S]{3}$' => ["a\nb", 'a b'],
            '^[\d\S]$' => ['^', ']', 'a', "\u{85}", '-', '/', '[', "\u{E9}"],
            '^[\S\/\[]$' => ['^', ']', 'a', "\u{85}", '-', '/', '[', "\u{E9}"],
        ];

        foreach ($holds as $pattern => $matched) {
            foreach ($values as $value) {
                self::assertSame(in_array($value, $matched, true), $this->eval(ConditionOperator::Matches, 'f', $pattern, ['f' => $value]), $pattern . ' on ' . json_encode($value));
            }
        }
    }

    /**
     * It would never hold on the server, in silence, and it may hold on the screen.
     */
    #[Test]
    #[DataProvider('refusedWhenBuilt')]
    public function aPatternThatTheServerCannotReadIsRefusedWhenTheFieldIsBuilt(mixed $pattern, string $why): void
    {
        foreach (['visibleWhen', 'hiddenWhen', 'requiredWhen', 'disabledWhen'] as $when) {
            $said = '';

            try {
                FieldFactory::text('f')->{$when}('g', ConditionOperator::Matches, $pattern);
            } catch (InvalidArgumentException $exception) {
                $said = $exception->getMessage();
            }

            self::assertStringContainsString($why, $said, $when);
        }
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function refusedWhenBuilt(): iterable
    {
        yield 'a flag of PCRE' => ['(?i)a', 'the group syntax "(?i"'];

        yield 'a set at the end of a range' => ['[a-\Sz]', 'the range in a character class'];

        yield 'a set at the start of a range' => ['[\S-z]', 'the range in a character class'];

        // A browser without the "v" flag reads these two as text.
        yield 'an intersection of sets' => ['[\w&&\d]', 'the doubled punctuator "&&"'];

        yield 'a subtraction of sets' => ['[!--b]', 'the class-set subtraction "--"'];

        yield 'a class inside a class' => ['[[a-z]]', 'the nested character class'];

        yield 'a text inside a class' => ['[\q{abc}]', 'the class-set string escape'];

        yield 'a property of texts' => ['\p{RGI_Emoji}', 'the Unicode property "\p{RGI_Emoji}"'];

        yield 'an escape that changes nothing' => ['a\-b', 'the identity escape "\-"'];

        yield 'a "-" at the edge of a class' => ['[a-]', 'the range in a character class'];

        yield 'an unescaped "(" in a class' => ['[(]', 'the unescaped "("'];

        yield 'a class that does not close' => ['[\S', 'the unclosed character class'];

        yield 'a group that does not close' => ['(', 'the unclosed group'];

        yield 'no pattern' => [123, 'int was given'];
    }

    #[Test]
    public function aSubjectThatIsNotUtf8NeverMatches(): void
    {
        self::assertFalse($this->eval(ConditionOperator::Matches, 'code', '.', ['code' => "\xff"]));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function eval(ConditionOperator $operator, string $field, mixed $value, array $values): bool
    {
        return $this->evaluator->evaluate(new Condition($field, $operator, $value), $values);
    }
}
