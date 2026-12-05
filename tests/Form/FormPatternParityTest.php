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
use Middag\Framework\Form\ConditionEvaluator;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Validation\PatternCompiler;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Ui\Condition\Condition;
use Middag\Ui\Shared\Enum\ConditionOperator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

/**
 * A field `pattern` has no delimiters or flags on either side and is tested
 * against the whole value: `^[a-z]+$` accepts and refuses the same strings in
 * the condition evaluator (`matches`) and in the server validator.
 *
 * @internal
 */
#[CoversClass(PatternCompiler::class)]
#[CoversClass(FormValidator::class)]
final class FormPatternParityTest extends TestCase
{
    #[Test]
    #[DataProvider('cases')]
    public function theServerAndTheConditionEvaluatorAgree(string $pattern, string $subject): void
    {
        $condition = new Condition('f', ConditionOperator::Matches, $pattern, Condition::KIND_VISIBLE_WHEN);
        $evaluator = new ConditionEvaluator();
        $clientSide = $evaluator->evaluate($condition, ['f' => $subject]);

        $errors = (new FormValidator($evaluator, Validation::createValidator(), new ViolationMessages(new ViolationKeyMap())))
            ->validate([FieldFactory::text('f')->required()->pattern($pattern)], ['f' => $subject]);

        self::assertSame($clientSide, $errors === [], sprintf('pattern %s on %s', $pattern, json_encode($subject)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cases(): iterable
    {
        foreach (['abc', 'ABC', 'abc1', 'a b', 'é', 'abc/'] as $subject) {
            yield 'letters, ' . json_encode($subject) => ['^[a-z]+$', $subject];
        }

        foreach (['a/b', 'a-b', 'a/', '/b'] as $subject) {
            yield 'a slash, ' . $subject => ['^[a-z]/[a-z]$', $subject];
        }

        foreach (['2026-12-24', '2026-1-24', '26-12-24', '2026-12-24x'] as $subject) {
            yield 'a date, ' . $subject => ['^\d{4}-\d{2}-\d{2}$', $subject];
        }

        foreach (['ab', 'abab', 'aba'] as $subject) {
            yield 'an alternation, ' . $subject => ['^(?:ab|abab)$', $subject];
        }
    }

    #[Test]
    public function aFieldPatternMatchesTheWholeValueWhileAConditionSearches(): void
    {
        // The two uses of a pattern differ on purpose: a field `pattern` is tested
        // against the whole value (ui FieldConstraints), a `matches` condition
        // searches it as `RegExp.test()` does. Anchored patterns agree (above).
        $evaluator = new ConditionEvaluator();
        $condition = new Condition('f', ConditionOperator::Matches, 'abc', Condition::KIND_VISIBLE_WHEN);
        $validator = new FormValidator($evaluator, Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()));
        $field = FieldFactory::text('f')->pattern('abc');

        self::assertTrue($evaluator->evaluate($condition, ['f' => 'xabcx']));
        self::assertArrayHasKey('f', $validator->validate([$field], ['f' => 'xabcx']));
        self::assertSame([], $validator->validate([$field], ['f' => 'abc']));
        self::assertSame([], $validator->validate([FieldFactory::text('f')->pattern('ab|abab')], ['f' => 'abab']));
        self::assertArrayHasKey('f', $validator->validate([FieldFactory::text('f')->pattern('ab|abab')], ['f' => 'aba']));
    }

    #[Test]
    public function aTrailingNewlineIsNotAMatchOnTheServerEither(): void
    {
        // Password values are never trimmed, so the newline reaches the pattern.
        $field = FieldFactory::password('pin')->pattern('^[a-z]+$');
        $validator = new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()));

        self::assertSame([], $validator->validate([$field], ['pin' => 'abc']));
        self::assertArrayHasKey('pin', $validator->validate([$field], ['pin' => "abc\n"]));
    }

    #[Test]
    public function theServerBuildsAnAnchoredUtf8Pattern(): void
    {
        self::assertSame('/(*UTF)^(?:^[a-z]+$)$/D', PatternCompiler::compile('^[a-z]+$'));
        self::assertSame('/(*UTF)^(?:a\/b)$/D', PatternCompiler::compile('a/b'));
        self::assertSame('/(*UTF)^(?:a\/b)$/D', PatternCompiler::compile('a\/b'));
    }

    #[Test]
    public function shorthandClassesAreAsciiLikeRegExp(): void
    {
        $validator = new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()));
        $ok = static fn (string $pattern, string $value): bool => $validator->validate([FieldFactory::text('f')->pattern($pattern)], ['f' => $value]) === [];

        self::assertTrue($ok('\d+', '123'));
        self::assertFalse($ok('\d+', "\u{0663}\u{0663}"));
        self::assertTrue($ok('\w+', 'abc_1'));
        self::assertFalse($ok('\w+', 'é'));
        self::assertTrue($ok('é+', 'éé'));
        self::assertTrue($ok('.', "\u{1F600}"));
    }

    #[Test]
    public function aPatternWithDelimitersIsNotTakenAsOne(): void
    {
        // '/^[a-z]+$/' is a pattern that wants slashes in the value, never a delimited one.
        $field = FieldFactory::text('f')->pattern('/^[a-z]+$/');
        $validator = new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()));

        self::assertArrayHasKey('f', $validator->validate([$field], ['f' => 'abc']));
    }

    #[Test]
    public function aPatternPcreCannotCompileIsRefusedLoudly(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PatternCompiler::compile('(unclosed');
    }

    /**
     * Expected results come from `new RegExp('^(?:' + pattern + ')$', 'v').test(subject)`,
     * the way the browser tests an HTML `pattern` attribute.
     */
    #[Test]
    #[DataProvider('ecmaScriptCases')]
    public function aFieldPatternIsTestedAsEcmaScript(string $pattern, string $subject, bool $expected): void
    {
        // A password is never trimmed, so a whitespace-only subject reaches the pattern.
        $validator = new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()));
        $errors = $validator->validate([FieldFactory::password('f')->pattern($pattern)], ['f' => $subject]);

        self::assertSame($expected, $errors === [], sprintf('pattern %s on %s', $pattern, json_encode($subject)));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function ecmaScriptCases(): iterable
    {
        $cases = [
            ['\s', "\u{A0}", true], ['\s', "\u{FEFF}", true], ['\s', "\u{2003}", true], ['\s', ' ', true],
            ['\s', "\u{85}", false], ['\s', "\u{180E}", false], ['\s', 'a', false],
            ['.', "\n", false], ['.', "\r", false], ['.', "\u{2028}", false], ['.', "\u{2029}", false],
            ['.', 'a', true], ['.', "\u{1F600}", true], ['.', "\u{85}", true],
            ['\u0041', 'A', true], ['\u{41}', 'A', true], ['\u{1F600}', "\u{1F600}", true],
            ['\uD83D\uDE00', "\u{1F600}", true],
            ['[\u0041-\u0043]+', 'ABC', true], ['[\u{41}-\u{43}]+', 'ABD', false],
            ['[^]', "\n", true], ['[^]', 'x', true], ['[^]', "\u{1F600}", true],
            ['[]', 'a', false],
        ];

        foreach ($cases as [$pattern, $subject, $expected]) {
            yield $pattern . ' on ' . json_encode($subject) => [$pattern, $subject, $expected];
        }
    }

    #[Test]
    #[DataProvider('untranslatablePatterns')]
    public function aPatternOutsideEcmaScriptIsRefused(string $pattern): void
    {
        $this->expectException(InvalidArgumentException::class);

        PatternCompiler::compile($pattern);
    }

    #[Test]
    #[DataProvider('untranslatablePatterns')]
    public function aFieldWithAPatternOutsideEcmaScriptIsRefusedWhenDefined(string $pattern): void
    {
        $this->expectException(InvalidArgumentException::class);

        FieldFactory::text('code')->pattern($pattern);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function untranslatablePatterns(): iterable
    {
        foreach (['(?i)abc', '\Aabc', '\p{Alphabetic}+', '(*UTF)a', 'a++', '\u{110000}', '\uD83D', '(unclosed', '[a-'] as $pattern) {
            yield $pattern => [$pattern];
        }
    }

    #[Test]
    public function aValueThatIsNotUtf8DoesNotMatch(): void
    {
        $field = FieldFactory::text('f')->pattern('.*');
        $validator = new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()));

        self::assertArrayHasKey('f', $validator->validate([$field], ['f' => "bad\xff"]));
    }
}
