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
use Middag\Framework\Form\Field\IntField;
use Middag\Framework\Form\Field\TextField;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Framework\Translation\TranslationProbeInterface;
use Middag\Ui\Form\Contract\FieldInterface;
use Middag\Ui\Form\FieldConstraints;
use Middag\Ui\Form\FieldDefinition;
use Middag\Ui\Form\FieldMessage;
use Middag\Ui\Form\Group;
use Middag\Ui\Shared\Enum\ConditionOperator;
use Middag\Ui\Shared\Enum\FieldType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Required-ness is read from the typed FieldConstraints (ui 0.5.0); attribute
 * max/min/pattern and custom Symfony constraints are enforced server-side via
 * the Symfony Validator.
 *
 * @internal
 */
#[CoversClass(FormValidator::class)]
final class FormValidatorTest extends TestCase
{
    #[Test]
    public function staticRequiredFieldFromConstraintsErrorsWhenEmpty(): void
    {
        $errors = $this->validator()->validate([(new TextField('name'))->required()], []);

        self::assertArrayHasKey('name', $errors);
    }

    #[Test]
    public function oneViolationIsOneStructuredMessage(): void
    {
        $errors = $this->validator()->validate([(new TextField('name'))->required()], []);

        $message = $errors['name'];
        self::assertInstanceOf(FieldMessage::class, $message);
        self::assertSame('This value should not be blank.', $message->message);
        self::assertSame('validation.not_blank', $message->key);
        self::assertSame('validators', $message->domain);
    }

    #[Test]
    public function severalViolationsAreAListOfStructuredMessagesWithParams(): void
    {
        $errors = $this->validator()->validate(
            [(new TextField('code'))->max(3)->rule(new Assert\EqualTo('abc'))],
            ['code' => 'abcd'],
        );

        $messages = $errors['code'];
        self::assertIsArray($messages);
        self::assertCount(2, $messages);
        self::assertContainsOnlyInstancesOf(FieldMessage::class, $messages);
        self::assertSame('validators', $messages[0]->domain);
        self::assertArrayHasKey('limit', $messages[0]->params);
        self::assertStringContainsString('"params":{', json_encode($messages[0], JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function requiredFieldPassesWhenPresent(): void
    {
        $errors = $this->validator()->validate([(new TextField('name'))->required()], ['name' => 'Acme']);

        self::assertSame([], $errors);
    }

    #[Test]
    public function optionalFieldDoesNotError(): void
    {
        $errors = $this->validator()->validate([new TextField('name')], []);

        self::assertSame([], $errors);
    }

    #[Test]
    public function ofTwoConditionsThatRequireTheLastOneCounts(): void
    {
        $schema = [(new TextField('reason'))
            ->requiredWhen('type', ConditionOperator::Eq, 'other')
            ->requiredWhen('urgent', ConditionOperator::Eq, 'yes')];

        self::assertSame([], $this->validator()->validate($schema, ['type' => 'other', 'urgent' => 'no', 'reason' => '']));
        self::assertArrayHasKey('reason', $this->validator()->validate($schema, ['type' => 'same', 'urgent' => 'yes', 'reason' => '']));
    }

    #[Test]
    public function requiredWhenConditionMakesFieldRequired(): void
    {
        $schema = [(new TextField('reason'))->requiredWhen('type', ConditionOperator::Eq, 'other')];

        self::assertArrayHasKey('reason', $this->validator()->validate($schema, ['type' => 'other']));
        self::assertSame([], $this->validator()->validate($schema, ['type' => 'standard']));
    }

    #[Test]
    public function attributeMaxConstraintStillEnforced(): void
    {
        $errors = $this->validator()->validate([(new TextField('code'))->max(3)], ['code' => 'abcd']);

        self::assertArrayHasKey('code', $errors);
    }

    #[Test]
    public function attributeMinAndPatternConstraintsStillEnforced(): void
    {
        $min = $this->validator()->validate([(new TextField('pin'))->min(4)], ['pin' => 'ab']);
        self::assertArrayHasKey('pin', $min);

        $pattern = $this->validator()->validate(
            [(new TextField('slug'))->pattern('/^[a-z]+$/')],
            ['slug' => 'NOPE1'],
        );
        self::assertArrayHasKey('slug', $pattern);
    }

    #[Test]
    public function numericFieldMaxBoundsTheValueNotTheLength(): void
    {
        // A 6-digit string is short by char-length but over the numeric max.
        $errors = $this->validator()->validate([(new IntField('estimate'))->max(100000)], ['estimate' => '999999']);
        self::assertArrayHasKey('estimate', $errors);

        $ok = $this->validator()->validate([(new IntField('estimate'))->max(100000)], ['estimate' => '42']);
        self::assertSame([], $ok);
    }

    #[Test]
    public function numericFieldMinBoundsTheValue(): void
    {
        $errors = $this->validator()->validate([(new IntField('qty'))->min(10)], ['qty' => '3']);

        self::assertArrayHasKey('qty', $errors);
    }

    #[Test]
    public function customConstraintIsEnforced(): void
    {
        $errors = $this->validator()->validate([(new TextField('token'))->rule(new Assert\EqualTo('expected'))], ['token' => 'nope']);
        self::assertArrayHasKey('token', $errors);

        $ok = $this->validator()->validate([(new TextField('token'))->rule(new Assert\EqualTo('expected'))], ['token' => 'expected']);
        self::assertSame([], $ok);
    }

    #[Test]
    public function customCallbackConstraintIsEnforced(): void
    {
        $rule = new Assert\Callback(static function (mixed $value, ExecutionContextInterface $context): void {
            if ($value !== 'ok') {
                $context->buildViolation('The flag field failed.')->addViolation();
            }
        });

        $errors = $this->validator()->validate([(new TextField('flag'))->rule($rule)], ['flag' => 'bad']);

        self::assertArrayHasKey('flag', $errors);
    }

    #[Test]
    public function optionalFieldWithAValueButNoConstraintsIsSkipped(): void
    {
        // Present value (not empty) on an optional field with no max/min/pattern
        // /custom rules → constraintsFor() is empty → the field is skipped.
        $errors = $this->validator()->validate([new TextField('note')], ['note' => 'anything']);

        self::assertSame([], $errors);
    }

    #[Test]
    public function violationMessagesAreRoutedThroughTheTranslator(): void
    {
        $translator = new class implements TranslatorInterface, TranslationProbeInterface {
            public function trans(?string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return (string) $id;
            }

            public function getLocale(): string
            {
                return 'en';
            }

            public function has(string $id, ?string $domain = null, ?string $locale = null): bool
            {
                return false;
            }
        };

        $validator = new FormValidator(new ConditionEvaluator(), Validation::createValidatorBuilder()->setTranslator($translator)->setTranslationDomain('validators')->getValidator(), new ViolationMessages(new ViolationKeyMap()));

        // A required-but-empty field still errors; the translator-backed builder
        // resolves the (passthrough) message, which becomes the fallback.
        $errors = $validator->validate([(new TextField('name'))->required()], []);

        self::assertArrayHasKey('name', $errors);
        $message = $errors['name'];
        self::assertInstanceOf(FieldMessage::class, $message);
        self::assertSame('This value should not be blank.', $message->message);
        self::assertSame('validation.not_blank', $message->key);
    }

    #[Test]
    public function nonArrayCustomRulesAttributeIsIgnored(): void
    {
        // `custom_rules` normally travels as an array (built by
        // AbstractField::rule()), but FieldDefinition::$attributes is an
        // untyped bag — a non-array value must be tolerated rather than
        // crash customConstraints(), and other constraints still apply.
        $field = new class implements FieldInterface {
            public function toDefinition(): FieldDefinition
            {
                return new FieldDefinition(
                    name: 'weird',
                    type: FieldType::Text,
                    label: null,
                    help: null,
                    default: null,
                    constraints: new FieldConstraints(required: true),
                    attributes: ['custom_rules' => 'not-an-array'],
                    conditions: [],
                    options: [],
                );
            }

            public function name(): string
            {
                return 'weird';
            }
        };

        $errors = $this->validator()->validate([$field], []);

        self::assertArrayHasKey('weird', $errors);
    }

    #[Test]
    public function layoutElementsAreFlattenedIntoTheirFields(): void
    {
        $schema = [Group::of('row')->fields((new TextField('a'))->required(), new TextField('b'))];

        $errors = $this->validator()->validate($schema, []);

        // The required child inside the group is reached and validated.
        self::assertArrayHasKey('a', $errors);
    }

    #[Test]
    public function selectRejectsAValueOutsideItsOptions(): void
    {
        $field = FieldFactory::select('status')->options(['open' => 'Open', 'closed' => 'Closed']);

        $errors = $this->validator()->validate([$field], ['status' => 'deleted']);

        self::assertInstanceOf(FieldMessage::class, $errors['status']);
        self::assertSame('validation.choice', $errors['status']->key);
        self::assertSame([], $this->validator()->validate([$field], ['status' => 'closed']));
    }

    #[Test]
    public function choiceValuesCompareAsStrings(): void
    {
        $radio = FieldFactory::radio('level')->options([1 => 'Low', 2 => 'High']);
        $native = (new GenericField('kind', FieldType::NativeSelect))->required();
        $structured = FieldFactory::select('plan')->options([['value' => 'pro', 'label' => 'Pro']]);

        self::assertSame([], $this->validator()->validate([$radio, $structured], ['level' => '2', 'plan' => 'pro']));
        self::assertSame([], $this->validator()->validate([$radio], ['level' => 1]));
        self::assertArrayHasKey('level', $this->validator()->validate([$radio], ['level' => '3']));
        self::assertArrayHasKey('plan', $this->validator()->validate([$structured], ['plan' => 'free']));
        // No list at all: no value may be chosen.
        self::assertArrayHasKey('kind', $this->validator()->validate([$native], ['kind' => 'anything']));
    }

    #[Test]
    public function optionsFromALoaderAreChecked(): void
    {
        $field = FieldFactory::select('owner')->optionsFrom(static fn (): array => ['1' => 'Ada']);

        self::assertSame([], $this->validator()->validate([$field], ['owner' => '1']));
        self::assertArrayHasKey('owner', $this->validator()->validate([$field], ['owner' => '99']));
    }

    #[Test]
    public function multiselectRejectsAnUnknownItemAndANonList(): void
    {
        $field = FieldFactory::multiselect('tags')->options(['a' => 'A', 'b' => 'B']);

        self::assertSame([], $this->validator()->validate([$field], ['tags' => ['a', 'b']]));
        self::assertArrayHasKey('tags', $this->validator()->validate([$field], ['tags' => ['a', 'z']]));

        $errors = $this->validator()->validate([$field], ['tags' => 'a']);
        self::assertInstanceOf(FieldMessage::class, $errors['tags']);
        self::assertSame('validation.type', $errors['tags']->key);
    }

    #[Test]
    public function anArrayOnASingleValueFieldIsOneTypeError(): void
    {
        $text = (new TextField('title'))->max(10)->pattern('/^a/');
        $select = FieldFactory::select('status')->options(['open' => 'Open']);

        $errors = $this->validator()->validate([$text, $select], ['title' => ['x', 'y'], 'status' => ['open']]);

        self::assertInstanceOf(FieldMessage::class, $errors['title']);
        self::assertSame('validation.type', $errors['title']->key);
        self::assertSame('scalar', $errors['title']->params['type'] ?? null);
        self::assertInstanceOf(FieldMessage::class, $errors['status']);
        self::assertSame('validation.type', $errors['status']->key);
    }

    #[Test]
    public function aNotBlankRuleMakesTheFieldRequiredWithItsOwnMessage(): void
    {
        $field = (new TextField('name'))->rule(new Assert\NotBlank(message: 'Name is required.'));

        $errors = $this->validator()->validate([$field], ['name' => '']);

        self::assertInstanceOf(FieldMessage::class, $errors['name']);
        self::assertSame('Name is required.', $errors['name']->message);
        self::assertInstanceOf(FieldMessage::class, $this->validator()->validate([$field->required()], [])['name']);
    }

    private function validator(): FormValidator
    {
        return new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()));
    }
}
