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
use Middag\Framework\Form\ConditionEvaluator;
use Middag\Framework\Form\Contract\FormValidatorInterface;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Ui\Block\Section;
use Middag\Ui\Form\Contract\FieldInterface;
use Middag\Ui\Form\Contract\FormInterface;
use Middag\Ui\Form\FormState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

/**
 * Drives the AbstractForm lifecycle (hydrate → validate → submit) through a
 * concrete anonymous subclass declaring a single required field.
 *
 * @internal
 */
#[CoversClass(AbstractForm::class)]
final class AbstractFormTest extends TestCase
{
    #[Test]
    public function freshFormIsNeitherSubmittedNorValid(): void
    {
        $form = $this->form();

        self::assertInstanceOf(FormState::class, $form->state());
        self::assertFalse($form->state()->isSubmitted());
        self::assertFalse($form->isSubmittedAndValid());
        self::assertSame([], $form->errors());
    }

    #[Test]
    public function schemaExposesTheDeclaredFields(): void
    {
        $schema = $this->form()->schema();

        self::assertCount(1, $schema);
        self::assertInstanceOf(FieldInterface::class, $schema[0]);
        self::assertSame('title', $schema[0]->name());
    }

    #[Test]
    public function hydrateMarksTheFormSubmittedAndExposesValues(): void
    {
        $form = $this->form();
        $form->hydrate(['title' => 'Hello']);

        self::assertTrue($form->state()->isSubmitted());
        self::assertSame(['title' => 'Hello'], $form->validated());
    }

    #[Test]
    public function validateCollectsErrorsForAnInvalidSubmission(): void
    {
        $form = $this->form();
        $form->hydrate(['title' => '']);
        $form->validate();

        self::assertArrayHasKey('title', $form->errors());
        self::assertFalse($form->isSubmittedAndValid());
    }

    #[Test]
    public function validSubmissionPassesAndSurfacesValidatedValues(): void
    {
        $form = $this->form();
        $form->hydrate(['title' => 'A valid title']);
        $form->validate();

        self::assertSame([], $form->errors());
        self::assertTrue($form->isSubmittedAndValid());
        self::assertSame(['title' => 'A valid title'], $form->validated());
    }

    #[Test]
    public function validatedDropsKeysTheSchemaDoesNotDeclare(): void
    {
        $form = $this->form();
        $form->hydrate(['title' => 'A valid title', 'role' => 'admin']);
        $form->validate();

        self::assertSame(['title' => 'A valid title'], $form->validated());
        self::assertSame(['title' => 'A valid title', 'role' => 'admin'], $form->state()->values());
    }

    public function testValidateDelegatesToAnyFormValidatorInterfaceImplementation(): void
    {
        $validator = new class implements FormValidatorInterface {
            /** @var list<array<string, mixed>> */
            public array $seen = [];

            public function validate(array $schema, array $values): array
            {
                $this->seen[] = $values;

                return ['title' => 'rejected by the host validator'];
            }
        };

        $form = new class($validator) extends AbstractForm {
            public function schema(): array
            {
                return [FieldFactory::text('title')];
            }
        };

        $form->hydrate(['title' => 'anything']);
        $form->validate();

        self::assertSame([['title' => 'anything']], $validator->seen);
        self::assertSame(['title' => 'rejected by the host validator'], $form->errors());
        self::assertFalse($form->isSubmittedAndValid());
    }

    #[Test]
    public function aPostedReadonlyValueIsDiscarded(): void
    {
        $form = new class(new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()))) extends AbstractForm {
            public function schema(): array
            {
                return [
                    FieldFactory::text('owner_id')->readonly()->default('42'),
                    FieldFactory::text('title')->required(),
                ];
            }
        };

        $form->hydrate(['owner_id' => '1', 'title' => 'A valid title']);
        $form->validate();

        self::assertTrue($form->isSubmittedAndValid());
        self::assertSame(['title' => 'A valid title'], $form->validated());
        self::assertArrayNotHasKey('owner_id', $form->state()->values());
    }

    #[Test]
    public function withAnErrorATextComesBackAsItWasTyped(): void
    {
        $form = new class(new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()))) extends AbstractForm {
            public function schema(): array
            {
                return [
                    FieldFactory::text('name')->label('Name')->required(),
                    FieldFactory::text('nick')->label('Nick'),
                    FieldFactory::integer('age')->label('Age'),
                    FieldFactory::text('fixed')->label('Fixed')->readonly(),
                    FieldFactory::text('empty')->label('Empty'),
                ];
            }
        };

        $form->hydrate(['name' => '  ', 'nick' => ' ana ', 'age' => ' 7 ', 'fixed' => ' x ', 'empty' => '']);
        self::assertSame(['name' => null, 'nick' => 'ana', 'age' => 7, 'empty' => null], $form->state()->values());

        $form->validate();
        self::assertSame(['name'], array_keys($form->errors()));
        self::assertSame(['name' => '  ', 'nick' => ' ana ', 'age' => 7, 'empty' => null], $form->state()->values());
        self::assertSame(['name' => null, 'nick' => 'ana', 'age' => 7, 'empty' => null], $form->validated());

        $form->hydrate(['name' => ' Ana ']);
        $form->validate();
        self::assertSame([], $form->errors());
        self::assertSame(['name' => 'Ana'], $form->state()->values());
        self::assertSame(['name' => 'Ana'], $form->validated());
    }

    #[Test]
    public function undeclaredFieldsNeverComeBackInValidated(): void
    {
        $form = new class(new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()))) extends AbstractForm {
            public function schema(): array
            {
                return [
                    Section::of('s')->fields(FieldFactory::text('title'), FieldFactory::checkbox('active')),
                    FieldFactory::display('note'),
                ];
            }
        };

        $form->hydrate(['title' => 'T', 'is_admin' => '1', 'role' => 'admin', 'note' => 'x', 'tags' => ['a']]);
        $form->validate();

        self::assertSame(['title' => 'T', 'active' => false], $form->validated());
    }

    #[Test]
    public function hydrateNormalizesTheInputAgainstTheSchema(): void
    {
        $form = new class(new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()))) extends AbstractForm {
            public function schema(): array
            {
                return [FieldFactory::text('title'), FieldFactory::integer('qty'), FieldFactory::checkbox('active'), FieldFactory::text('bio')];
            }
        };

        $form->hydrate(['title' => '  Hi  ', 'qty' => '7', 'bio' => '   ']);
        $form->validate();

        self::assertEquals(['title' => 'Hi', 'qty' => 7, 'bio' => null, 'active' => false], $form->validated());
        self::assertTrue($form->isSubmittedAndValid());
    }

    private function form(): FormInterface
    {
        $validator = new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()));

        return new class($validator) extends AbstractForm {
            public function schema(): array
            {
                return [FieldFactory::text('title')->required()];
            }
        };
    }
}
