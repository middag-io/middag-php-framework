<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Translation;

use Middag\Framework\Translation\CatalogueComparison;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(CatalogueComparison::class)]
final class CatalogueComparisonTest extends TestCase
{
    #[Test]
    public function anEmptyTextIsMissing(): void
    {
        $comparison = CatalogueComparison::between(['undo' => 'Undo', 'blank' => ''], ['undo' => ' ', 'blank' => '']);

        self::assertSame(['undo'], $comparison->missing);
        self::assertSame([], $comparison->extra);
        self::assertSame([], $comparison->values);
    }

    #[Test]
    public function itSaysWhatIsMissingWhatIsLeftOverAndWhatHasOtherValues(): void
    {
        $comparison = CatalogueComparison::between(
            ['save' => 'Save', 'undo' => 'Undo', 'sent' => '%who% sent %n% files', 'bad' => 'Until %day%'],
            ['save' => 'Salvar', 'sent' => '%n% arquivos de %who%', 'bad' => 'Até %dia%', 'old' => 'Antigo'],
        );

        self::assertSame([['undo'], ['old'], ['bad']], [$comparison->missing, $comparison->extra, $comparison->values]);
        self::assertFalse($comparison->isSame());
        self::assertTrue(CatalogueComparison::between(['a' => 'One'], ['a' => 'Um'])->isSame());
        self::assertSame(['404'], CatalogueComparison::between(['404' => 'Not found'], [])->missing, 'a key that is a number');
    }

    #[Test]
    #[DataProvider('texts')]
    public function aValueIsReadInEachFormThatALibraryWrites(string $reference, string $text, bool $same): void
    {
        self::assertSame($same ? [] : ['k'], CatalogueComparison::between(['k' => $reference], ['k' => $text])->values);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function texts(): iterable
    {
        yield 'the validator, with other spaces' => ['At most {{ limit }}.', 'No máximo {{limit}}.', true];

        yield 'the validator, another name' => ['At most {{ limit }}.', 'No máximo {{ limite }}.', false];

        yield 'one value less' => ['%who% sent %n%', '%who% enviou', false];

        yield 'one more plural form' => ['one %count% file|%count% files', '%count% plik|%count% pliki|%count% plików', true];

        yield 'ICU' => ['Hello, {who}', 'Olá, {quem}', false];

        yield 'an ICU plural, whose forms are text' => ['{n, plural, one {file} other {# files}}', '{n, plural, one {arquivo} other {# arquivos}}', true];

        yield 'an ICU plural of another value' => ['{n, plural, other {# files}}', '{total, plural, other {# arquivos}}', false];

        yield 'a value beside an ICU plural' => ['Hi {name}, {n, plural, one {# file} other {# files}}', 'Oi {nome}, {n, plural, one {# arquivo} other {# arquivos}}', false];

        yield 'an ICU value with a type, another name' => ['On {day, date, short}', 'Em {dia, date, short}', false];

        yield 'an ICU value that one language writes with no type' => ['{n, number} files', '{n} arquivos', true];

        yield 'a language with no plural' => ['{n, plural, one {# day} other {# days}}', '{n} 日', true];

        yield 'an ICU choice inside another' => ['{g, select, other {{n, plural, other {# files}}}}', '{g, select, other {{n, plural, other {# arquivos}}}}', true];

        yield 'a value inside a case, another name' => ['{n, plural, one {{name} has a file} other {{name} has # files}}', '{n, plural, one {{nome} tem um arquivo} other {{nome} tem # arquivos}}', false];

        yield 'a value inside a case, left out' => ['{n, plural, one {{name} sent it} other {{name} sent #}}', '{n, plural, one {enviou} other {enviou #}}', false];

        yield 'a language with no plural, with the value of the case' => ['{n, plural, one {{name} sent a file} other {{name} sent # files}}', '{name} 送信 {n}', true];

        yield 'a quoted brace is text' => ["{n, plural, one {a '{' b} other {file}}", '{n, plural, one {a b} other {arquivo}}', true];

        yield 'a brace that nobody closes' => ['{n, plural, one {a', '{n', false];

        yield 'an apostrophe before a value' => ['The {name}', "L'{name}", true];

        yield 'a value after a number' => ['H2%name%', 'H2%nome%', false];

        yield 'Moodle' => ['Hello, {$a->name}', 'Olá, {$a->nome}', false];

        yield 'Moodle, one value' => ['Hello, {$a}', 'Olá, {$a}', true];

        yield 'a range of percentages is not a value' => ['From 10%-20% off', 'De 10% a 20%', true];

        yield 'a percentage is not a value' => ['Save 10% of 50% now', 'Economize 10% de 50% agora', true];
    }
}
