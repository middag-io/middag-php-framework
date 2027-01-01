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

use Middag\Framework\Form\AbstractForm;
use Middag\Framework\Form\ConditionEvaluator;
use Middag\Framework\Form\Contract\FormValidatorInterface;
use Middag\Framework\Form\Field\GenericField;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Input\InputNormalizer;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Ui\Form\Contract\FieldInterface;
use Middag\Ui\Shared\Enum\ConditionOperator;
use Middag\Ui\Shared\Enum\FieldType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validation;

/**
 * The screen and the server give the same answer to a field that is turned off, and
 * to a text with line breaks.
 *
 * @internal
 */
#[CoversClass(FormValidator::class)]
#[CoversClass(InputNormalizer::class)]
final class FormSameAnswerTest extends TestCase
{
    #[Test]
    #[DataProvider('required')]
    public function aRequiredFieldThatIsTurnedOffIsNotAskedFor(FieldInterface $field, mixed $empty): void
    {
        $schema = [FieldFactory::text('mode'), $field->disabledWhen('mode', ConditionOperator::Eq, 'auto')];

        self::assertSame([], $this->submit($schema, ['mode' => 'auto', 'note' => $empty])->errors());
        self::assertSame(['note'], array_keys($this->submit($schema, ['mode' => 'manual', 'note' => $empty])->errors()));
    }

    /**
     * @return iterable<string, array{FieldInterface, mixed}>
     */
    public static function required(): iterable
    {
        yield 'a text' => [FieldFactory::text('note')->required(), ''];

        yield 'a text by its rule' => [FieldFactory::text('note')->rule(new Assert\NotBlank()), ''];

        yield 'a text by a condition' => [FieldFactory::text('note')->requiredWhen('mode', ConditionOperator::Exists, null), ''];

        yield 'a list' => [(new GenericField('note', FieldType::Tags))->required(), []];

        yield 'a box' => [FieldFactory::checkbox('note')->required(), false];

        yield 'a box by its rule' => [FieldFactory::checkbox('note')->rule(new Assert\NotBlank()), false];
    }

    #[Test]
    public function aValueSentForAFieldThatIsTurnedOffIsStillChecked(): void
    {
        $schema = [FieldFactory::text('mode'), FieldFactory::text('note')->required()->max(3)->disabledWhen('mode', ConditionOperator::Eq, 'auto')];

        self::assertSame('abc', $this->submit($schema, ['mode' => 'auto', 'note' => 'abc'])->validated()['note']);
        self::assertSame(['note'], array_keys($this->submit($schema, ['mode' => 'auto', 'note' => 'abcd'])->errors()));
    }

    /** The screen counts one character for each break. JSON has one, and a form with a file has two. */
    #[Test]
    public function aLineBreakIsOneCharacterHoweverTheBrowserSendsIt(): void
    {
        foreach ([FieldFactory::textarea('note')->max(5), (new GenericField('note', FieldType::Richtext))->rule(new Assert\Length(max: 5))] as $field) {
            foreach (["a\nb\nc", "a\r\nb\r\nc", "a\rb\rc"] as $sent) {
                $form = $this->submit([$field], ['note' => $sent]);

                self::assertSame([], $form->errors(), (string) json_encode($sent));
                self::assertSame("a\nb\nc", $form->validated()['note']);
            }

            self::assertSame(['note'], array_keys($this->submit([$field], ['note' => "a\r\nb\r\ncd"])->errors()));
        }
    }

    #[Test]
    public function aConditionReadsTheTextWithTheBreaksOfTheScreen(): void
    {
        $schema = [FieldFactory::textarea('note'), FieldFactory::text('more')->visibleWhen('note', ConditionOperator::Matches, '^a\nb$')];

        foreach (["a\nb", "a\r\nb"] as $sent) {
            self::assertSame('x', $this->submit($schema, ['note' => $sent, 'more' => 'x'])->validated()['more']);
        }
    }

    /** In any other field the breaks were not typed by a person. */
    #[Test]
    public function aHiddenValueArrivesAsItCame(): void
    {
        self::assertSame("a\r\nb", $this->submit([FieldFactory::hidden('note')], ['note' => "a\r\nb"])->validated()['note']);
    }

    /**
     * @param list<FieldInterface> $schema
     * @param array<string, mixed> $sent
     */
    private function submit(array $schema, array $sent): AbstractForm
    {
        $validator = new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()));
        $form = new class($validator, $schema) extends AbstractForm {
            /**
             * @param list<FieldInterface> $fields
             */
            public function __construct(FormValidatorInterface $validator, private readonly array $fields)
            {
                parent::__construct($validator);
            }

            public function schema(): array
            {
                return $this->fields;
            }
        };
        $form->hydrate($sent);
        $form->validate();

        return $form;
    }
}
