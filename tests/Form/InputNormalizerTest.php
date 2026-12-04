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

use Middag\Framework\Form\Field\GenericField;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\Input\InputNormalizer;
use Middag\Ui\Block\Contract\LayoutElementInterface;
use Middag\Ui\Block\Section;
use Middag\Ui\Form\Contract\FieldInterface;
use Middag\Ui\Shared\Enum\FieldType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Normalization of a posted payload: trim, `''` to `null`, the field's type,
 * a checkbox and a switch as `bool` (absent is `false`).
 *
 * @internal
 */
#[CoversClass(InputNormalizer::class)]
final class InputNormalizerTest extends TestCase
{
    #[Test]
    public function stringsAreTrimmedAndAnEmptyOneBecomesNull(): void
    {
        $out = $this->normalize([FieldFactory::text('a'), FieldFactory::text('b'), FieldFactory::text('c'), FieldFactory::textarea('d')], [
            'a' => "  hello \n",
            'b' => '   ',
            'c' => '',
            'd' => "\u{200B}\u{00A0}x\u{FEFF}",
        ]);

        self::assertSame(['a' => 'hello', 'b' => null, 'c' => null, 'd' => 'x'], $out);
    }

    #[Test]
    public function nulAndTheLateInvisibleCharactersAreTrimmed(): void
    {
        $out = $this->normalize([FieldFactory::text('a'), FieldFactory::text('b')], ['a' => "\0x\0", 'b' => "\u{2065}y\u{2065}"]);

        self::assertSame(['a' => 'x', 'b' => 'y'], $out);
    }

    #[Test]
    public function aLongRunOfWhitespaceIsTrimmedInLinearTime(): void
    {
        $previous = [ini_get('pcre.jit'), ini_get('pcre.backtrack_limit')];
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '5000');

        try {
            $out = $this->normalize([FieldFactory::text('a')], ['a' => 'a' . str_repeat(' ', 20000) . "b\u{00A0}"]);
        } finally {
            ini_set('pcre.jit', (string) $previous[0]);
            ini_set('pcre.backtrack_limit', (string) $previous[1]);
        }

        // The trailing no-break space is gone: the trim did not fall back to trim().
        self::assertSame(20002, strlen((string) $out['a']));
    }

    #[Test]
    public function trimRunsBeforeEmptyToNull(): void
    {
        self::assertSame(['a' => null], $this->normalize([FieldFactory::text('a')], ['a' => " \t\n"]));
    }

    #[Test]
    public function aPasswordIsNeverTrimmedButEmptyIsStillNull(): void
    {
        $out = $this->normalize([FieldFactory::password('secret'), FieldFactory::password('other')], ['secret' => '  pass  ', 'other' => '']);

        self::assertSame(['secret' => '  pass  ', 'other' => null], $out);
    }

    #[Test]
    public function nestedArraysAreNormalizedToo(): void
    {
        $out = $this->normalize([FieldFactory::multiselect('tags')], ['tags' => [' a ', '', ' ', 'b']]);

        // A multi-value field drops its empty entries.
        self::assertSame(['tags' => ['a', 'b']], $out);
    }

    #[Test]
    #[DataProvider('coercions')]
    public function aValueTakesTheTypeOfItsField(FieldType $type, mixed $posted, mixed $expected): void
    {
        self::assertSame(['f' => $expected], $this->normalize([new GenericField('f', $type)], ['f' => $posted]));
    }

    /**
     * @return iterable<string, array{FieldType, mixed, mixed}>
     */
    public static function coercions(): iterable
    {
        yield 'int' => [FieldType::Int, '42', 42];

        yield 'int, negative' => [FieldType::Int, '-7', -7];

        yield 'int, plus and leading zeros' => [FieldType::Int, '+007', 7];

        yield 'int, negative zero' => [FieldType::Int, '-0', 0];

        yield 'int, negative zeros' => [FieldType::Int, '-000', 0];

        yield 'int, not an integer' => [FieldType::Int, '4.5', '4.5'];

        yield 'int, text' => [FieldType::Int, 'abc', 'abc'];

        yield 'int, overflow stays as posted' => [FieldType::Int, '99999999999999999999', '99999999999999999999'];

        yield 'int, already an int' => [FieldType::Int, 5, 5];

        yield 'float' => [FieldType::Float, '4.5', 4.5];

        yield 'float, whole' => [FieldType::Float, '3', 3.0];

        yield 'float, text' => [FieldType::Float, 'x', 'x'];

        yield 'float, infinity stays as posted' => [FieldType::Float, '1e999', '1e999'];

        yield 'slider' => [FieldType::Slider, '2.5', 2.5];

        yield 'duration' => [FieldType::Duration, '3600', 3600];

        yield 'text keeps digits as text' => [FieldType::Text, '007', '007'];

        yield 'hidden keeps digits as text' => [FieldType::Hidden, '12', '12'];

        yield 'entity picker keeps ids as text' => [FieldType::EntityPicker, '12', '12'];
    }

    #[Test]
    #[DataProvider('booleans')]
    public function aCheckboxAndASwitchAreBooleans(mixed $posted, mixed $expected): void
    {
        self::assertSame(['c' => $expected, 's' => $expected], $this->normalize(
            [FieldFactory::checkbox('c'), FieldFactory::toggle('s')],
            ['c' => $posted, 's' => $posted],
        ));
    }

    /**
     * @return iterable<string, array{mixed, mixed}>
     */
    public static function booleans(): iterable
    {
        yield 'on' => ['on', true];

        yield 'one' => ['1', true];

        yield 'true' => ['true', true];

        yield 'bool true' => [true, true];

        yield 'zero' => ['0', false];

        yield 'false' => ['false', false];

        yield 'off' => ['off', false];

        yield 'empty' => ['', false];

        yield 'null' => [null, false];

        yield 'not a boolean stays as posted' => ['maybe', 'maybe'];
    }

    #[Test]
    public function anAbsentCheckboxOrSwitchIsFalse(): void
    {
        self::assertSame(['c' => false, 's' => false], $this->normalize([FieldFactory::checkbox('c'), FieldFactory::toggle('s')], []));
    }

    #[Test]
    public function anAbsentFieldOfAnotherTypeStaysAbsent(): void
    {
        self::assertSame([], $this->normalize([FieldFactory::text('a'), FieldFactory::integer('n')], []));
    }

    #[Test]
    public function aReadonlyFieldIsDroppedEvenInsideALayoutElement(): void
    {
        $schema = [Section::of('s')->fields(FieldFactory::text('locked')->readonly(), FieldFactory::text('open'))];

        self::assertSame(['open' => 'x'], $this->normalize($schema, ['locked' => 'posted', 'open' => ' x ']));
    }

    #[Test]
    public function keysTheSchemaDoesNotDeclarePassThroughUntouched(): void
    {
        self::assertSame(['a' => 'x', 'extra' => ' raw '], $this->normalize([FieldFactory::text('a')], ['a' => 'x', 'extra' => ' raw ']));
    }

    #[Test]
    public function displayOnlyFieldsAreLeftAlone(): void
    {
        self::assertSame(['note' => ' x '], $this->normalize([FieldFactory::display('note'), FieldFactory::header('head')], ['note' => ' x ']));
    }

    /**
     * @param array<int, FieldInterface|LayoutElementInterface> $schema
     * @param array<string, mixed>                              $input
     *
     * @return array<string, mixed>
     */
    private function normalize(array $schema, array $input): array
    {
        return (new InputNormalizer())->normalize($schema, $input);
    }
}
