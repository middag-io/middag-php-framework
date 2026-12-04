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
     * Patterns the `v` flag accepts and the server cannot translate faithfully.
     */
    private const array UNTRANSLATABLE = [
        '[\w&&\D]', '[\w--\d]', '[a[bc]]', '[\q{ab}]', '[a&&b]', '[a-z&&[^aeiou]]', '[a--b]', '[\p{L}]',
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
    public function aConditionKeepsTheFlaglessGrammar(): void
    {
        // Valid without flags (legacy syntax) though invalid under "v": a condition keeps reading it.
        foreach (['a{', '[a-z-]', 'a{,3}', '[/]', '\-', '(a)\2'] as $pattern) {
            self::assertNotNull(EcmaScriptPattern::toPcre($pattern), $pattern);
        }

        $evaluator = new ConditionEvaluator();
        $condition = new Condition('f', ConditionOperator::Matches, '^[a-z-]+$', Condition::KIND_VISIBLE_WHEN);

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
