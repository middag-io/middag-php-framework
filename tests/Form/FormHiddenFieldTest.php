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

use Closure;
use Middag\Framework\Form\AbstractForm;
use Middag\Framework\Form\ConditionEvaluator;
use Middag\Framework\Form\Contract\FormValidatorInterface;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\FieldVisibility;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Ui\Block\Section;
use Middag\Ui\Form\Contract\FieldInterface;
use Middag\Ui\Shared\Enum\ConditionOperator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

/**
 * The server applies the conditions of the fields again: a hidden field is not
 * required, and a value sent for it does not reach whoever saves.
 *
 * @internal
 */
#[CoversClass(FieldVisibility::class)]
#[CoversClass(FormValidator::class)]
#[CoversClass(AbstractForm::class)]
final class FormHiddenFieldTest extends TestCase
{
    #[Test]
    public function aFieldThatTheConditionHidesIsNotRequired(): void
    {
        $person = $this->submit($this->enrolment(...), ['kind' => 'person', 'name' => 'Ana', 'age' => '30', 'accepts' => '1']);
        $company = $this->submit($this->enrolment(...), ['kind' => 'company', 'name' => 'Ana', 'age' => '30', 'accepts' => '1']);

        self::assertTrue($person->isSubmittedAndValid());
        self::assertSame(['company_name'], array_keys($company->errors()));
    }

    #[Test]
    public function aValueSentForAHiddenFieldDoesNotArrive(): void
    {
        $sent = ['kind' => 'person', 'name' => 'Ana', 'age' => '30', 'accepts' => '1', 'company_name' => 'Sneaky'];
        $person = $this->submit($this->enrolment(...), $sent);
        $company = $this->submit($this->enrolment(...), ['kind' => 'company'] + $sent);

        self::assertTrue($person->isSubmittedAndValid());
        self::assertEquals(['kind' => 'person', 'name' => 'Ana', 'age' => 30, 'accepts' => true], $person->validated());
        self::assertSame('Sneaky', $company->validated()['company_name']);
        // The state keeps what was sent, to show the form again after an error.
        self::assertSame('Sneaky', $person->state()->values()['company_name']);
    }

    #[Test]
    public function aValueSentForAHiddenFieldIsNotChecked(): void
    {
        $schema = static fn (): array => [
            FieldFactory::text('kind'),
            FieldFactory::text('code')->max(3)->visibleWhen('kind', ConditionOperator::Eq, 'company'),
        ];

        self::assertSame([], $this->submit($schema, ['kind' => 'person', 'code' => 'too long'])->errors());
        self::assertArrayHasKey('code', $this->submit($schema, ['kind' => 'company', 'code' => 'too long'])->errors());
    }

    #[Test]
    public function aFieldBecomesRequiredByAConditionOnlyWhileItShows(): void
    {
        $sent = ['kind' => 'person', 'name' => 'Ana', 'accepts' => '1'];

        self::assertSame(['guardian'], array_keys($this->submit($this->enrolment(...), $sent + ['age' => '17'])->errors()));
        self::assertSame([], $this->submit($this->enrolment(...), $sent + ['age' => '18'])->errors());
        self::assertSame([], $this->submit($this->enrolment(...), $sent + ['age' => '17', 'guardian' => 'Bia'])->errors());
        self::assertSame([], $this->submit($this->enrolment(...), $sent)->errors());

        $hidden = static fn (): array => [
            FieldFactory::integer('age'),
            FieldFactory::text('guardian')
                ->requiredWhen('age', ConditionOperator::Lt, 18)
                ->hiddenWhen('age', ConditionOperator::Lt, 18),
        ];

        self::assertSame([], $this->submit($hidden, ['age' => '17'])->errors());
    }

    #[Test]
    public function aBoxThatIsHiddenHasNoKeyInPlaceOfNo(): void
    {
        $schema = static fn (): array => [
            FieldFactory::text('kind'),
            FieldFactory::checkbox('notify')->hiddenWhen('kind', ConditionOperator::Eq, 'person'),
        ];

        self::assertSame(['kind' => 'person'], $this->submit($schema, ['kind' => 'person'])->validated());
        self::assertSame(['kind' => 'company', 'notify' => false], $this->submit($schema, ['kind' => 'company'])->validated());
    }

    /**
     * @param Closure(): array<int, FieldInterface> $schema
     * @param array<string, mixed>                  $sent
     * @param list<string>                          $arrived
     */
    #[Test]
    #[DataProvider('chains')]
    public function aFieldThatDependsOnAHiddenOneReadsItAsNotSent(Closure $schema, array $sent, array $arrived): void
    {
        self::assertSame($arrived, array_keys($this->submit($schema, $sent)->validated()));
    }

    /** @return iterable<string, array{Closure(): array<int, FieldInterface>, array<string, mixed>, list<string>}> */
    public static function chains(): iterable
    {
        $sent = ['a' => 'no', 'b' => 'yes', 'c' => 'yes', 'd' => 'x'];

        yield 'three in a row, declared backwards' => [static fn (): array => [
            FieldFactory::text('d')->visibleWhen('c', ConditionOperator::Eq, 'yes'),
            FieldFactory::text('c')->visibleWhen('b', ConditionOperator::Eq, 'yes'),
            FieldFactory::text('b')->visibleWhen('a', ConditionOperator::Eq, 'yes'),
            FieldFactory::text('a'),
        ], $sent, ['a']];

        yield 'hidden by one that is hidden itself, so it shows' => [static fn (): array => [
            FieldFactory::text('a'),
            FieldFactory::text('b')->visibleWhen('a', ConditionOperator::Eq, 'yes'),
            FieldFactory::text('c')->hiddenWhen('b', ConditionOperator::Eq, 'yes'),
        ], $sent, ['a', 'c']];

        yield 'two that show each other' => [static fn (): array => [
            FieldFactory::text('a')->visibleWhen('b', ConditionOperator::Truthy, null),
            FieldFactory::text('b')->visibleWhen('a', ConditionOperator::Truthy, null),
        ], $sent, ['a', 'b']];

        yield 'one that hides itself: what was received decides' => [static fn (): array => [
            FieldFactory::text('a')->hiddenWhen('a', ConditionOperator::Eq, 'no'),
            FieldFactory::text('b'),
        ], $sent, ['b']];
    }

    #[Test]
    public function aConditionOnAFixedFieldReadsWhatTheFormShows(): void
    {
        $schema = static fn (): array => [
            FieldFactory::text('kind')->readonly()->default('company'),
            FieldFactory::display('plan')->default('basic'),
            FieldFactory::text('company_name')->visibleWhen('kind', ConditionOperator::Eq, 'company'),
            FieldFactory::text('seats')->visibleWhen('plan', ConditionOperator::Eq, 'full'),
        ];

        $form = $this->submit($schema, ['kind' => 'person', 'plan' => 'full', 'company_name' => 'ACME', 'seats' => '3']);

        self::assertSame(['company_name' => 'ACME'], $form->validated());
    }

    #[Test]
    public function theLastConditionOfAKindCountsAsOnTheScreen(): void
    {
        $schema = static fn (): array => [
            FieldFactory::text('a'),
            FieldFactory::text('b')
                ->visibleWhen('a', ConditionOperator::Eq, 'one')
                ->visibleWhen('a', ConditionOperator::Eq, 'two'),
        ];

        self::assertSame(['a', 'b'], array_keys($this->submit($schema, ['a' => 'two', 'b' => 'x'])->validated()));
        self::assertSame(['a'], array_keys($this->submit($schema, ['a' => 'one', 'b' => 'x'])->validated()));
    }

    #[Test]
    public function aNameThatTheSchemaHasTwiceArrivesWhileOneOfTheTwoShows(): void
    {
        $schema = static fn (): array => [
            FieldFactory::text('kind'),
            Section::of('person')->fields(FieldFactory::text('document')->visibleWhen('kind', ConditionOperator::Eq, 'person')),
            Section::of('company')->fields(FieldFactory::text('document')->visibleWhen('kind', ConditionOperator::Eq, 'company')),
        ];

        self::assertSame(['kind', 'document'], array_keys($this->submit($schema, ['kind' => 'person', 'document' => '1'])->validated()));
        self::assertSame(['kind'], array_keys($this->submit($schema, ['kind' => 'other', 'document' => '1'])->validated()));
    }

    #[Test]
    public function whatTheRecordHadIsLeftAsItIsUnlessTheFormAsks(): void
    {
        $sent = ['kind' => 'person', 'name' => 'Ana', 'age' => '30', 'accepts' => '1', 'company_name' => ''];
        $form = $this->submit($this->enrolment(...), $sent);

        self::assertSame([], $form->clearedFields());
        self::assertArrayNotHasKey('company_name', $form->validated());
        self::assertSame(
            ['company_name' => 'ACME', 'kind' => 'person', 'name' => 'Ana', 'age' => 30, 'accepts' => true],
            array_replace(['company_name' => 'ACME'], $form->validated()),
        );
    }

    #[Test]
    public function aFormThatAsksReceivesTheFieldsToEmpty(): void
    {
        $sent = ['kind' => 'person', 'name' => 'Ana', 'age' => '30', 'accepts' => '1', 'company_name' => 'Sneaky'];
        $person = $this->submit($this->enrolment(...), $sent, clears: true);

        self::assertSame(['company_name'], $person->clearedFields());
        self::assertArrayNotHasKey('company_name', $person->validated());
        self::assertSame([], $this->submit($this->enrolment(...), ['kind' => 'company'] + $sent, clears: true)->clearedFields());
    }

    #[Test]
    public function aFormWithAnErrorOrNotSentEmptiesNothing(): void
    {
        self::assertSame([], $this->submit($this->enrolment(...), ['kind' => 'person'], clears: true)->clearedFields());
        self::assertSame([], $this->form($this->enrolment(...), clears: true)->clearedFields());
    }

    #[Test]
    public function aFieldThatThePersonCannotChangeIsNeverEmptied(): void
    {
        $schema = static fn (): array => [
            FieldFactory::text('kind'),
            FieldFactory::text('owner')->readonly()->visibleWhen('kind', ConditionOperator::Eq, 'company'),
            FieldFactory::display('note')->visibleWhen('kind', ConditionOperator::Eq, 'company'),
            FieldFactory::text('company_name')->visibleWhen('kind', ConditionOperator::Eq, 'company'),
        ];

        self::assertSame(['company_name'], $this->submit($schema, ['kind' => 'person'], clears: true)->clearedFields());
    }

    /**
     * @return array<int, FieldInterface>
     */
    private function enrolment(): array
    {
        return [
            FieldFactory::text('kind')->required(),
            FieldFactory::text('name')->required(),
            FieldFactory::text('company_name')->required()->visibleWhen('kind', ConditionOperator::Eq, 'company'),
            FieldFactory::integer('age'),
            FieldFactory::text('guardian')->requiredWhen('age', ConditionOperator::Lt, 18),
            FieldFactory::checkbox('accepts'),
        ];
    }

    /**
     * @param Closure(): array<int, mixed> $schema
     * @param array<string, mixed>         $sent
     */
    private function submit(Closure $schema, array $sent, bool $clears = false): AbstractForm
    {
        $form = $this->form($schema, $clears);
        $form->hydrate($sent);
        $form->validate();

        return $form;
    }

    /**
     * @param Closure(): array<int, mixed> $schema
     */
    private function form(Closure $schema, bool $clears = false): AbstractForm
    {
        $validator = new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()));

        return new class($validator, $schema, $clears) extends AbstractForm {
            public function __construct(FormValidatorInterface $validator, private readonly Closure $fields, private readonly bool $clears)
            {
                parent::__construct($validator);
            }

            public function schema(): array
            {
                return ($this->fields)();
            }

            protected function clearsHiddenFields(): bool
            {
                return $this->clears;
            }
        };
    }
}
