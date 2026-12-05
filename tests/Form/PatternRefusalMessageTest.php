<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form;

use InvalidArgumentException;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\Validation\EcmaScriptPattern;
use Middag\Framework\Form\Validation\PatternCompiler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A refused field pattern names the construct that failed.
 *
 * @internal
 */
#[CoversClass(PatternCompiler::class)]
#[CoversClass(EcmaScriptPattern::class)]
final class PatternRefusalMessageTest extends TestCase
{
    #[Test]
    #[DataProvider('refusals')]
    public function theMessageNamesTheRefusedConstruct(string $pattern, string $construct): void
    {
        try {
            PatternCompiler::compile($pattern);
            self::fail('The pattern must be refused.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::assertStringContainsString($construct, $invalidArgumentException->getMessage());
            self::assertStringContainsString($pattern, $invalidArgumentException->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusals(): iterable
    {
        $cases = [
            ['(*UTF)a', 'the PCRE verb "(*"'],
            ['(?i)abc', 'the group syntax "(?i"'],
            ['(?>a)', 'the group syntax "(?>"'],
            ['a)', 'an unmatched ")"'],
            ['(unclosed', 'the unclosed group "("'],
            ['[a', 'the unclosed character class "["'],
            ['[a-', 'the range in a character class'],
            ['a++', 'the possessive quantifier "++"'],
            ['a**', 'the quantifier "*" that follows a quantifier'],
            ['*a', 'the quantifier "*" that follows a quantifier, an assertion, a lookaround or nothing'],
            ['{2}', 'the "{" that does not follow an atom'],
            ['a{,2}', 'the "{" that is not a quantifier'],
            ['a}', 'the unescaped "}"'],
            ['a]', 'the unescaped "]"'],
            ['a\\', 'the trailing backslash'],
            ['[\B]', 'the escape "\B" inside a character class'],
            ['\A', 'the escape "\A"'],
            ['\Qa\E', 'the escape "\Q"'],
            ['a\-b', 'the identity escape "\-"'],
            ['\01', 'the legacy octal escape "\01"'],
            ['\c1', 'the control escape "\c" without a letter'],
            ['\xZ', 'the hexadecimal escape "\x"'],
            ['\p{Alphabetic}+', 'the Unicode property "\p{Alphabetic}"'],
            ['\p', 'the malformed property escape "\p"'],
            ['\u{110000}', 'the code point escape "\u{110000}"'],
            ['\uD83D', 'the lone surrogate escape "\uD83D"'],
            ['\uZZ', 'the unicode escape "\u" without four hex digits'],
            ['(a)*\1', 'the back reference "\1" to a group inside a repeated group'],
            ['(?<n>a)*\k<n>', 'the back reference "\k<n>" to a group inside a repeated group'],
            ['\2(a)', 'the back reference "\2" to a group that does not exist'],
            ['\k<nope>', 'the back reference "\k" to a group that does not exist'],
            ['(a)[\1]', 'the back reference "\1" inside a character class'],
            ['[a-\d]', 'the range in a character class'],
            ['[(]', 'the unescaped "(" in a character class'],
            ['[A-Za-z0-9_-]+', 'the range in a character class whose end is missing'],
            ['[a-]', 'the range in a character class whose end is missing'],
            ['[ab-]', 'the range in a character class whose end is missing'],
            ['[\d-]', 'the range in a character class whose end is missing'],
            ['[a--b]', 'the class-set subtraction "--" in a character class'],
            ['[\w--\d]', 'the class-set subtraction "--" in a character class'],
            ['[[a]]', 'the nested character class "[" in a character class'],
            ['[\q{ab}]', 'the class-set string escape "\q{}" in a character class'],
            ['[a&&b]', 'the doubled punctuator "&&" in a character class'],
        ];

        foreach ($cases as [$pattern, $construct]) {
            yield $pattern => [$pattern, $construct];
        }
    }

    #[Test]
    public function theFieldDefinitionCarriesTheSameMessage(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('the back reference "\1" to a group inside a repeated group');

        FieldFactory::text('code')->pattern('(a)*\1');
    }

    #[Test]
    public function aTranslatablePatternHasNoRefusal(): void
    {
        self::assertNull(EcmaScriptPattern::refusal('^[a-z]+$', true));
    }
}
