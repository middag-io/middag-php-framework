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

use Middag\Framework\Form\ConditionEvaluator;
use Middag\Framework\Form\EntitySourceRegistry;
use Middag\Framework\Form\Field\EntityPickerField;
use Middag\Framework\Form\Field\GenericField;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Schema\ChoiceDeclaration;
use Middag\Framework\Form\Validation\ServerConstraints;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Tests\Form\Fixture\AllowsAnythingSource;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Ui\Shared\Enum\FieldType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Validator\Validation;

/**
 * Every field type carries a typed constraint: the value of the right type
 * passes, one of the wrong type is a violation and never an exception.
 *
 * @internal
 */
#[CoversClass(ServerConstraints::class)]
#[CoversClass(FormValidator::class)]
final class FormTypedConstraintsTest extends TestCase
{
    /**
     * @param list<mixed> $valid
     * @param list<mixed> $invalid
     */
    #[Test]
    #[DataProvider('types')]
    public function theTypedConstraintAcceptsItsTypeAndRefusesAnother(FieldType $type, array $valid, array $invalid): void
    {
        // The source allows everything, so a field of choice shows its typed
        // constraint alone.
        $field = ChoiceDeclaration::isChoice($type)
            ? (new EntityPickerField('f', $type))->source('anything')
            : new GenericField('f', $type);
        $sources = new EntitySourceRegistry();
        $sources->register('anything', new AllowsAnythingSource());
        $validator = new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()), sources: $sources);

        foreach ($valid as $value) {
            self::assertSame([], $validator->validate([$field], ['f' => $value]), $type->value . ' accepts ' . json_encode($value));
        }

        foreach ($invalid as $value) {
            self::assertArrayHasKey('f', $validator->validate([$field], ['f' => $value]), $type->value . ' refuses ' . (is_object($value) ? 'an object' : json_encode($value)));
        }
    }

    /**
     * @return iterable<string, array{FieldType, list<mixed>, list<mixed>}>
     */
    public static function types(): iterable
    {
        yield 'text' => [FieldType::Text, ['hello', 5], [['a'], new stdClass()]];

        yield 'textarea' => [FieldType::Textarea, ['hello'], [['a']]];

        yield 'richtext' => [FieldType::Richtext, ['<p>x</p>'], [['a']]];

        yield 'password' => [FieldType::Password, ['secret'], [['a']]];

        yield 'otp' => [FieldType::Otp, ['123456'], [['1']]];

        yield 'hidden' => [FieldType::Hidden, ['x'], [['x']]];

        yield 'email' => [FieldType::Email, ['a@b.example'], ['not an email', ['a@b.example']]];

        yield 'url' => [FieldType::Url, ['https://middag.io/x'], ['javascript:alert(1)', 'middag.io', ['https://a.example']]];

        yield 'int' => [FieldType::Int, [5, '5', 0], ['5.5', 'abc', [5], true]];

        yield 'float' => [FieldType::Float, [5, '5.5', 0.5], ['abc', [5], true]];

        yield 'slider' => [FieldType::Slider, [5, '2.5'], ['abc', [1]]];

        yield 'select' => [FieldType::Select, ['a', 1], [['a']]];

        yield 'native select' => [FieldType::NativeSelect, ['a'], [['a']]];

        yield 'radio' => [FieldType::Radio, ['a'], [['a']]];

        yield 'checkbox' => [FieldType::Checkbox, [true, false, 'on', '0'], ['maybe', ['x']]];

        yield 'switch' => [FieldType::Switch, [true, false, '1'], ['perhaps', ['x']]];

        yield 'date' => [FieldType::Date, ['2026-12-24'], ['24/12/2026', '2026-02-31', ['2026-12-24']]];

        yield 'datetime' => [FieldType::DateTime, ['2026-12-24T10:30', '2026-12-24T10:30:15'], ['2026-12-24', '2026-12-24 10:30', ['x']]];

        yield 'time' => [FieldType::Time, ['10:30', '10:30:15'], ['25:00', 'noon', ['10:30']]];

        yield 'duration' => [FieldType::Duration, [0, 3600, '60'], [-1, '1.5', 'abc', [1]]];

        yield 'multiselect' => [FieldType::Multiselect, [['a', 'b']], ['a']];

        yield 'tags' => [FieldType::Tags, [['a', 'b']], ['a', [['nested']]]];

        yield 'entity picker' => [FieldType::EntityPicker, ['12', ['12', '13']], [new stdClass()]];

        yield 'autocomplete' => [FieldType::Autocomplete, ['x', ['x']], [new stdClass()]];
    }

    #[Test]
    public function everyFieldTypeHasATypedConstraintRow(): void
    {
        $covered = [];
        foreach (self::types() as [$type]) {
            $covered[] = $type;
        }

        // File, Static and Header take no typed constraint (an upload or display-only).
        $expected = array_filter(FieldType::cases(), static fn (FieldType $type): bool => !in_array($type, [FieldType::File, FieldType::Static, FieldType::Header], true));

        self::assertEqualsCanonicalizing($expected, $covered);

        foreach (FieldType::cases() as $type) {
            // The match has no default: an unhandled case would throw here.
            ServerConstraints::typeConstraints($type);
            $this->addToAssertionCount(1);
        }
    }
}
