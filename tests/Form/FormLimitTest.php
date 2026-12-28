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

use Middag\Framework\Form\AbstractForm;
use Middag\Framework\Form\ChoiceContext;
use Middag\Framework\Form\ConditionEvaluator;
use Middag\Framework\Form\Contract\EntitySourceInterface;
use Middag\Framework\Form\Contract\FormValidatorInterface;
use Middag\Framework\Form\EntitySourceRegistry;
use Middag\Framework\Form\Field\EntityPickerField;
use Middag\Framework\Form\Field\GenericField;
use Middag\Framework\Form\Field\SelectField;
use Middag\Framework\Form\Field\TextareaField;
use Middag\Framework\Form\Field\TextField;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Schema\SchemaFields;
use Middag\Framework\Form\Validation\ServerConstraints;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Ui\Block\Section;
use Middag\Ui\Form\Contract\FieldInterface;
use Middag\Ui\Form\FieldMessage;
use Middag\Ui\Shared\Enum\FieldType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validation;

/**
 * A text and a list have a limit even when nobody wrote one, and a form refuses
 * a field that it does not have when it asks to.
 *
 * @internal
 */
#[CoversClass(AbstractForm::class)]
#[CoversClass(EntityPickerField::class)]
#[CoversClass(FormValidator::class)]
#[CoversClass(GenericField::class)]
#[CoversClass(SchemaFields::class)]
#[CoversClass(SelectField::class)]
#[CoversClass(ServerConstraints::class)]
#[CoversClass(TextareaField::class)]
#[CoversClass(TextField::class)]
final class FormLimitTest extends TestCase
{
    #[Test]
    #[DataProvider('texts')]
    public function aTextWithNoLimitStopsAtTheDefaultOne(FieldInterface $field): void
    {
        // Two bytes each, so bytes would refuse the first one.
        self::assertSame([], $this->errors($field, str_repeat('é', 10_000)));

        $error = $this->errors($field, str_repeat('é', 10_001))['x'];
        self::assertInstanceOf(FieldMessage::class, $error);
        self::assertSame('validation.length.too_long', $error->key);
        self::assertSame(10_000, $error->params['limit']);
        self::assertStringNotContainsString('é', $error->message);
    }

    /** @return iterable<string, array{FieldInterface}> */
    public static function texts(): iterable
    {
        yield 'text' => [FieldFactory::text('x')];

        yield 'text area' => [FieldFactory::textarea('x')];

        yield 'hidden' => [FieldFactory::hidden('x')];

        yield 'rich text' => [new GenericField('x', FieldType::Richtext)];

        yield 'with another rule' => [FieldFactory::text('x')->rule(new Assert\Length(min: 2))];
    }

    #[Test]
    #[DataProvider('longerTexts')]
    public function theLimitThatTheFieldSaysWins(FieldInterface $field): void
    {
        self::assertSame([], $this->errors($field, str_repeat('a', 20_000)));
        self::assertArrayHasKey('x', $this->errors($field, str_repeat('a', 20_001)));
    }

    /** @return iterable<string, array{FieldInterface}> */
    public static function longerTexts(): iterable
    {
        yield 'text' => [FieldFactory::text('x')->max(20_000)];

        yield 'text area' => [FieldFactory::textarea('x')->max(20_000)];

        yield 'rich text' => [(new GenericField('x', FieldType::Richtext))->max(20_000)];

        yield 'a rule, as on a DTO' => [(new GenericField('x', FieldType::Text))->rule(new Assert\Length(max: 20_000))];

        yield 'a rule inside another one' => [FieldFactory::text('x')->rule(new Assert\Sequentially([new Assert\Length(max: 20_000)]))];
    }

    #[Test]
    public function aListWithNoLimitStopsAtTheDefaultOne(): void
    {
        $tags = new GenericField('x', FieldType::Tags);

        self::assertSame([], $this->errors($tags, array_fill(0, 1_000, 'a')));

        $error = $this->errors($tags, array_fill(0, 1_001, 'a'))['x'];
        self::assertInstanceOf(FieldMessage::class, $error);
        self::assertSame('validation.count.too_many', $error->key);

        self::assertArrayHasKey('x', $this->errors($tags, ['a', str_repeat('a', 10_001)]));
        self::assertSame([], $this->errors((new GenericField('x', FieldType::Tags))->max(20_000), [str_repeat('a', 10_001)]));
        self::assertArrayHasKey('x', $this->errors((new GenericField('x', FieldType::Tags))->max(3), ['abc', 'abcd']));
    }

    #[Test]
    public function theNumberOfItemsThatTheFieldSaysWins(): void
    {
        $sent = array_fill(0, 1_500, 'a');
        $options = ['a' => 'A'];

        self::assertArrayHasKey('x', $this->errors(FieldFactory::multiselect('x')->options($options), $sent));
        self::assertSame([], $this->errors(FieldFactory::multiselect('x')->options($options)->maxItems(1_500), $sent));
        self::assertArrayHasKey('x', $this->errors(FieldFactory::multiselect('x')->options($options)->maxItems(2), ['a', 'a', 'a']));
        self::assertSame([], $this->errors((new GenericField('x', FieldType::Tags))->maxItems(1_500), $sent));
        self::assertSame([], $this->errors((new GenericField('x', FieldType::Tags))->rule(new Assert\Count(max: 1_500)), $sent));
    }

    #[Test]
    public function aSourceIsNotAskedAboutAListThatIsTooLong(): void
    {
        $source = $this->createMock(EntitySourceInterface::class);
        $source->expects(self::once())->method('choosable')->willReturnCallback(
            static fn (ChoiceContext $context, array $values): array => array_map(static fn (int|string $id): array => ['value' => $id, 'label' => 'A', 'allowed' => true], $values),
        );
        $sources = new EntitySourceRegistry();
        $sources->register('people', $source);

        $field = FieldFactory::entityPicker('x')->source('people')->maxItems(2);

        self::assertArrayHasKey('x', $this->errors($field, ['1', '2', '3'], $sources));
        self::assertSame([], $this->errors($field, ['1', '2'], $sources));
    }

    #[Test]
    public function aTextThatIsNotUtf8IsStillCounted(): void
    {
        self::assertSame([], $this->errors(FieldFactory::text('x'), "caf\xe9"));
        self::assertArrayHasKey('x', $this->errors(FieldFactory::text('x'), str_repeat("\xe9", 10_001)));
    }

    #[Test]
    public function aFieldThatTheFormDoesNotHaveIsLeftOut(): void
    {
        $form = $this->form(refuses: false);
        $form->hydrate(['title' => 'A', 'nickname' => 'B']);
        $form->validate();

        self::assertTrue($form->isSubmittedAndValid());
        self::assertSame(['title' => 'A'], $form->validated());
    }

    #[Test]
    public function aFormThatAsksRefusesItByItsName(): void
    {
        $form = $this->form(refuses: true);
        $form->hydrate(['title' => '', 'is_admin' => '1', 'note' => 'x', 'owner' => '2']);
        $form->validate();

        self::assertFalse($form->isSubmittedAndValid());
        self::assertSame(['title', 'is_admin'], array_keys($form->errors()));
        self::assertInstanceOf(FieldMessage::class, $form->errors()['is_admin']);
        self::assertSame('validation.unknown_field', $form->errors()['is_admin']->key);
        self::assertSame('This field was not expected.', $form->errors()['is_admin']->message);
    }

    #[Test]
    public function whatThePageSendsForItselfIsNotAnUnknownField(): void
    {
        $form = $this->form(refuses: true);
        $form->hydrate(['title' => 'A', 'id' => '7', '_token' => 't', '_method' => 'PUT', 'save' => '1']);
        $form->validate();

        self::assertTrue($form->isSubmittedAndValid());
        self::assertSame(['title' => 'A'], $form->validated());
    }

    #[Test]
    public function aValidatorOfTheHostThatDoesNotKnowTheErrorStillRefuses(): void
    {
        $validator = $this->createStub(FormValidatorInterface::class);
        $validator->method('validate')->willReturn([]);

        $form = $this->form(refuses: true, validator: $validator);
        $form->hydrate(['title' => 'A', 'is_admin' => '1']);
        $form->validate();

        self::assertSame(['is_admin'], array_keys($form->errors()));
    }

    private function form(bool $refuses, ?FormValidatorInterface $validator = null): AbstractForm
    {
        return new class($validator ?? $this->validator(), $refuses) extends AbstractForm {
            public function __construct(FormValidatorInterface $validator, private readonly bool $refuses)
            {
                parent::__construct($validator);
            }

            public function schema(): array
            {
                return [
                    Section::of('s')->fields(FieldFactory::text('title')->required()),
                    FieldFactory::display('note'),
                    FieldFactory::text('owner')->readonly(),
                ];
            }

            protected function refusesUnknownFields(): bool
            {
                return $this->refuses;
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function errors(FieldInterface $field, mixed $value, ?EntitySourceRegistry $sources = null): array
    {
        return $this->validator($sources)->validate([$field], ['x' => $value]);
    }

    private function validator(?EntitySourceRegistry $sources = null): FormValidator
    {
        return new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()), sources: $sources);
    }
}
