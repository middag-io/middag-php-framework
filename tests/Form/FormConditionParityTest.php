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
use Middag\Framework\Form\Field\AbstractField;
use Middag\Framework\Form\Field\GenericField;
use Middag\Framework\Form\Field\TextField;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\FieldVisibility;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Renderer\InertiaFieldMapper;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Tests\Form\Fixture\ScreenForm;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Ui\Form\Contract\FieldInterface;
use Middag\Ui\Shared\Enum\ConditionOperator;
use Middag\Ui\Shared\Enum\FieldType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

/**
 * The server and the screen give the same answer for a condition, so a field
 * that the person saw and filled is never left out in silence.
 *
 * @internal
 */
#[CoversClass(ConditionEvaluator::class)]
#[CoversClass(FieldVisibility::class)]
#[CoversClass(InertiaFieldMapper::class)]
#[CoversClass(AbstractForm::class)]
final class FormConditionParityTest extends TestCase
{
    private const array EXPECTED = [true, false, null, '', 1, 0, 18, 1.0, 1.5, 'a', 'true', '1'];

    /** What a person leaves in each kind of field, spaces included. */
    private const array TYPED = [
        'text' => ['', 'a', ' a', '  ', '0', '1', 'true', 'null', '18'],
        'select' => ['', 'a', '1'],
        'integer' => [null, 0, 1, 18],
        'decimal' => [null, 1.5, 1],
        'checkbox' => [false, true],
        'multiselect' => [[], ['a'], ['a', '1']],
        'tags' => [[], ['a']],
    ];

    #[Test]
    public function theServerAndTheScreenCompareTheSameWayInEveryCase(): void
    {
        $held = [[], ...array_map(static fn (mixed $value): array => ['f' => $value], [null, '', true, false, 0, 1, 18, 1.5, 1.0, '1', '0', 'true', '18', 'a', ['a'], ['a', 'b'], []])];
        $different = [];
        $cases = 0;

        foreach ([ConditionOperator::Eq, ConditionOperator::Neq, ConditionOperator::In, ConditionOperator::NotIn] as $operator) {
            foreach (self::EXPECTED as $expected) {
                $field = FieldFactory::text('z')->visibleWhen('f', $operator, self::operand($operator, $expected))->toDefinition();
                $onThePage = (new InertiaFieldMapper())->map($field)['props']['visibleWhen'];

                foreach ($held as $values) {
                    ++$cases;

                    if (ScreenForm::holds($onThePage, $values) !== (new ConditionEvaluator())->evaluate($field->conditions[0], $values)) {
                        $different[] = json_encode([$operator->value, $expected, $values]);
                    }
                }
            }
        }

        self::assertSame(864, $cases);
        self::assertSame([], $different);
    }

    #[Test]
    public function whatThePersonSawAndFilledArrivesInEveryKindOfField(): void
    {
        $lost = [];
        $cases = 0;

        foreach (self::conditions() as [$operator, $expected]) {
            foreach (self::TYPED as $kind => $typed) {
                foreach ([true, false] as $shows) {
                    $schema = [self::field($kind, 'first'), self::dependent($shows, $operator, $expected)];

                    foreach ($typed as $value) {
                        ++$cases;
                        $sent = ScreenForm::submit(self::onThePage($schema), ['first' => $value, 'second' => 'typed']);

                        if (array_keys($sent) !== array_keys($this->submit($schema, $sent)->validated())) {
                            $lost[] = json_encode([$kind, $value, $shows, $operator->value, $expected, $sent]);
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(2_000, $cases);
        self::assertSame([], $lost);
    }

    /**
     * The screen still holds the value of a hidden field and does not send it.
     */
    #[Test]
    public function whatThePersonSawArrivesAlsoWhenItDependsOnAHiddenField(): void
    {
        $lost = [];

        foreach (self::conditions() as [$operator, $expected]) {
            foreach (self::TYPED as $kind => $typed) {
                foreach ([true, false] as $shows) {
                    $schema = [
                        FieldFactory::text('kind'),
                        self::field($kind, 'first')->visibleWhen('kind', ConditionOperator::Eq, 'company'),
                        self::dependent($shows, $operator, $expected),
                    ];

                    foreach ($typed as $value) {
                        $sent = ScreenForm::submit(self::onThePage($schema), ['kind' => 'person', 'first' => $value, 'second' => 'typed']);
                        $arrived = $this->submit($schema, $sent)->validated();

                        if (array_diff_key($sent, $arrived) !== []) {
                            $lost[] = json_encode([$kind, $value, $shows, $operator->value, $expected, $sent]);
                        }

                        self::assertArrayNotHasKey('first', $arrived);
                    }
                }
            }
        }

        self::assertSame([], $lost);
    }

    /**
     * @return iterable<array{ConditionOperator, mixed}>
     */
    private static function conditions(): iterable
    {
        foreach ([ConditionOperator::Eq, ConditionOperator::Neq, ConditionOperator::In, ConditionOperator::NotIn] as $operator) {
            foreach (self::EXPECTED as $expected) {
                yield [$operator, self::operand($operator, $expected)];
            }
        }

        foreach ([ConditionOperator::Truthy, ConditionOperator::Falsy, ConditionOperator::Exists, ConditionOperator::Empty] as $operator) {
            yield [$operator, null];
        }
    }

    private static function operand(ConditionOperator $operator, mixed $expected): mixed
    {
        return in_array($operator, [ConditionOperator::In, ConditionOperator::NotIn], true) ? [$expected] : $expected;
    }

    private static function dependent(bool $shows, ConditionOperator $operator, mixed $expected): TextField
    {
        $field = FieldFactory::text('second');

        return $shows ? $field->visibleWhen('first', $operator, $expected) : $field->hiddenWhen('first', $operator, $expected);
    }

    private static function field(string $kind, string $name): AbstractField
    {
        $options = ['a' => 'A', '1' => 'One'];

        return match ($kind) {
            'select' => FieldFactory::select($name)->options($options),
            'multiselect' => FieldFactory::multiselect($name)->options($options),
            'tags' => new GenericField($name, FieldType::Tags),
            default => FieldFactory::{$kind}($name),
        };
    }

    /**
     * @param list<FieldInterface> $schema
     *
     * @return list<array{key: string, component: string, props: array<string, mixed>}>
     */
    private static function onThePage(array $schema): array
    {
        return array_map(static fn (FieldInterface $field): array => (new InertiaFieldMapper())->map($field->toDefinition()), $schema);
    }

    /**
     * @param list<FieldInterface> $schema
     * @param array<string, mixed> $sent
     */
    private function submit(array $schema, array $sent): AbstractForm
    {
        $validator = new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()));
        $form = new class($validator, $schema) extends AbstractForm {
            /** @param list<FieldInterface> $fields */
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
        self::assertSame([], $form->errors());

        return $form;
    }
}
