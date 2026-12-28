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
use Middag\Framework\Form\Field\GenericField;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Schema\ChoiceDeclaration;
use Middag\Framework\Form\Schema\FieldSchemaReader;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Http\Serializer\RequestSerializerDefinitions;
use Middag\Framework\Tests\Form\Fixture\ChoiceDto;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Ui\Form\FieldMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;

/**
 * A select of a DTO has the same answer in the form and on the hydrated object.
 *
 * @internal
 */
#[CoversClass(ChoiceDeclaration::class)]
#[CoversClass(FieldSchemaReader::class)]
#[CoversClass(FormValidator::class)]
#[CoversClass(GenericField::class)]
final class DtoChoiceTest extends TestCase
{
    #[Test]
    #[DataProvider('choices')]
    public function theFormAndTheObjectGiveTheSameAnswer(string $field, int|string $value, bool $accepted): void
    {
        self::assertSame($accepted, $this->formErrors([$field => $value]) === [], 'the form');
        self::assertSame($accepted, $this->objectAccepts([$field => $value]), 'the object');
    }

    /** @return iterable<string, array{string, int|string, bool}> */
    public static function choices(): iterable
    {
        yield 'an enum with no rule' => ['status', 'open', true];

        yield 'no case of the enum' => ['status', 'bogus', false];

        yield 'an enum of numbers' => ['level', 2, true];

        yield 'no number of the enum' => ['level', 9, false];

        yield 'a case that the rule lists' => ['narrow', 'open', true];

        yield 'a case that the rule does not list' => ['narrow', 'closed', false];

        yield 'the cases given by a callback' => ['any_case', 'closed', true];

        yield 'a compound' => ['colour', 'red', true];

        yield 'outside the compound' => ['colour', 'black', false];

        yield 'a composite' => ['size', 'small', true];

        yield 'outside the composite' => ['size', 'huge', false];

        yield 'a method of the object' => ['owner', 'ada', true];

        yield 'a static method inside a composite' => ['shape', 'round', true];
    }

    /**
     * Only the object can read these two lists, so it is the one that refuses.
     */
    #[Test]
    public function aListThatOnlyTheObjectReadsIsLeftToTheObject(): void
    {
        foreach (['owner', 'shape'] as $field) {
            self::assertSame([], $this->formErrors([$field => 'bogus']));
            self::assertFalse($this->objectAccepts([$field => 'bogus']));
        }
    }

    #[Test]
    public function aSelectWithNoListStillAcceptsNothing(): void
    {
        self::assertSame(['loose'], array_keys($this->formErrors(['loose' => 'anything'])));
    }

    #[Test]
    public function theCasesAreTheOptionsAndANumberMayComeAsText(): void
    {
        $definitions = [];

        foreach ((new FieldSchemaReader())->read(ChoiceDto::class) as $field) {
            $definitions[$field->name()] = $field->toDefinition();
        }

        self::assertSame(['open' => 'Open', 'closed' => 'Closed'], $definitions['status']->options);
        self::assertSame([], $this->formErrors(['level' => '2']));
    }

    #[Test]
    public function aValueOutsideAnEnumIsOneError(): void
    {
        $error = $this->formErrors(['status' => 'bogus'])['status'];

        self::assertInstanceOf(FieldMessage::class, $error);
        self::assertSame('validation.choice', $error->key);
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function formErrors(array $values): array
    {
        $validator = new FormValidator(new ConditionEvaluator(), RequestSerializerDefinitions::createValidator(), new ViolationMessages(new ViolationKeyMap()));

        return $validator->validate((new FieldSchemaReader())->read(ChoiceDto::class), $values);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function objectAccepts(array $values): bool
    {
        try {
            $dto = RequestSerializerDefinitions::createSerializer()->denormalize($values, ChoiceDto::class);
        } catch (NotNormalizableValueException) {
            return false;
        }

        return count(RequestSerializerDefinitions::createValidator()->validate($dto)) === 0;
    }
}
