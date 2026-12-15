<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form;

use DateTimeImmutable;
use Middag\Framework\Form\Contract\FormValidatorInterface;
use Middag\Framework\Form\Input\InputNormalizer;
use Middag\Framework\Form\Schema\SchemaFields;
use Middag\Framework\Form\Validation\ServerConstraints;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;
use Middag\Ui\Block\Contract\LayoutElementInterface;
use Middag\Ui\Condition\Condition;
use Middag\Ui\Form\Contract\FieldInterface;
use Middag\Ui\Form\FieldDefinition;
use Middag\Ui\Form\FieldMessage;
use Middag\Ui\Shared\Enum\FieldType;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Validates form values against a schema of fields using the Symfony Validator
 * the container provides (it carries the host translator, when there is one).
 *
 * The values are first normalized against the schema ({@see InputNormalizer}:
 * trim, `''` to `null`, the field's type, a checkbox or switch as `bool`, a
 * read-only field discarded). Then, for each field (layout elements
 * flattened), the Symfony constraints are:
 *
 * - `NotBlank` when the field is required (static or condition-based); a
 *   custom `NotBlank` rule makes the field required and replaces it;
 * - the typed constraint of the field type ({@see ServerConstraints::typeConstraints()}),
 *   checked first: a value of the wrong type is reported alone;
 * - the bounds and shape the field declares ({@see ServerConstraints::forField()}):
 *   number `min`/`max`/`step`, text length, `pattern` (no delimiters, tested
 *   against the whole value), file `maxSize` and `accept`; and the date
 *   `min`/`max`/`step`, which exist on the server only. A date or date-time
 *   is ISO 8601 ({@see ServerConstraints::parseDate()}); without an offset it
 *   is read in the input time zone of the bound
 *   {@see InputTimeZoneProviderInterface} (UTC without one);
 * - the custom Symfony constraints attached with `AbstractField::rule()`;
 * - a select, native select, radio or multiselect with static options only
 *   accepts their values (`Choice`, compared as strings). Options from a loader
 *   are not checked here.
 *
 * An optional field with an empty value is skipped entirely, mirroring Symfony's
 * own treatment of null/empty for length and regex constraints and keeping
 * comparison constraints from firing on an empty string. A read-only field is
 * not validated: its posted value is discarded.
 *
 * Returns per-field errors as ui {@see FieldMessage}s: one when there is
 * exactly one error, or a list when several constraints are violated. Each
 * carries the violation message, its key and domain, and the params by name
 * without Symfony's delimiters ({@see ViolationMessages}).
 *
 * @internal
 */
final readonly class FormValidator implements FormValidatorInterface
{
    public function __construct(
        private ConditionEvaluator $evaluator,
        private ValidatorInterface $validator,
        private ViolationMessages $messages,
        private InputNormalizer $normalizer = new InputNormalizer(),
        private ?InputTimeZoneProviderInterface $timeZones = null,
    ) {}

    /**
     * Validate the given values against the schema.
     *
     * @param array<int, FieldInterface|LayoutElementInterface> $schema
     * @param array<string, mixed>                              $values
     *
     * @return array<string, FieldMessage|list<FieldMessage>>
     */
    public function validate(array $schema, array $values): array
    {
        $errors = [];
        $values = $this->normalizer->normalize($schema, $values);

        foreach (SchemaFields::flatten($schema) as $field) {
            $def = $field->toDefinition();

            // A read-only value is discarded, so there is nothing to validate.
            if (($def->attributes['readonly'] ?? false) === true) {
                continue;
            }

            $value = $values[$def->name] ?? null;
            $isRequired = $this->isFieldRequired($def, $values);

            // Optional + empty: nothing to validate.
            if (!$isRequired && in_array($value, [null, '', []], true)) {
                continue;
            }

            $messages = [];

            foreach ($this->violationsFor($def, $value, $isRequired) as $violation) {
                $messages[] = $this->messages->fieldMessage($violation);
            }

            if ($messages === []) {
                continue;
            }

            $errors[$def->name] = count($messages) === 1 ? $messages[0] : $messages;
        }

        return $errors;
    }

    /**
     * The violations of one submitted value.
     *
     * A value of the wrong type is reported alone (the typed constraint of the
     * field type), so length, pattern and choice checks never see a value
     * they cannot read. A select, native select, radio or multiselect with
     * static options also refuses a value outside them (Symfony's `Choice`).
     *
     * @return list<ConstraintViolationInterface>
     */
    private function violationsFor(FieldDefinition $def, mixed $value, bool $isRequired): array
    {
        $blank = $isRequired && !$this->hasCustomNotBlank($def) ? [new Assert\NotBlank()] : [];

        $typed = [...$this->validator->validate($value, ServerConstraints::typeConstraints($def->type))];

        if ($typed !== []) {
            return [...$this->validator->validate($value, $blank), ...$typed];
        }

        $violations = [];
        $constraints = [...$blank, ...ServerConstraints::forField($def)];

        if ($constraints !== []) {
            array_push($violations, ...$this->validator->validate($value, $constraints));
        }

        $custom = $this->customConstraints($def->attributes);

        if ($custom !== []) {
            array_push($violations, ...$this->validator->validate($value, $custom));
        }

        if ($violations === [] && in_array($def->type, [FieldType::Date, FieldType::DateTime], true)) {
            $zone = $this->timeZones?->inputTimeZone();
            $date = ServerConstraints::parseDate($def->type, $value, $zone);
            $bounds = $date instanceof DateTimeImmutable ? ServerConstraints::dateConstraints($def, $zone) : [];

            if ($bounds !== []) {
                array_push($violations, ...$this->validator->validate($date, $bounds));
            }
        }

        $choices = $this->allowedChoices($def);

        if ($choices === null || $value === null || $value === '') {
            return $violations;
        }

        $choice = $def->type === FieldType::Multiselect
            ? $this->validator->validate(array_map($this->choiceValue(...), (array) $value), [new Assert\Choice(choices: $choices, multiple: true)])
            : $this->validator->validate($this->choiceValue($value), [new Assert\Choice(choices: $choices)]);

        array_push($violations, ...$choice);

        return $violations;
    }

    /**
     * The values a choice field accepts, as the strings the renderer sends
     * them as, or null when the field is not a choice field or its options
     * are not static (an options loader is resolved at render time only).
     *
     * @return null|list<string>
     */
    private function allowedChoices(FieldDefinition $def): ?array
    {
        if (!in_array($def->type, [FieldType::Select, FieldType::NativeSelect, FieldType::Radio, FieldType::Multiselect], true)) {
            return null;
        }

        if (isset($def->attributes['options_loader']) || $def->options === []) {
            return null;
        }

        $choices = [];

        foreach ($def->options as $key => $option) {
            $choices[] = is_array($option) && isset($option['value'], $option['label']) && is_scalar($option['value'])
                ? (string) $option['value']
                : (string) $key;
        }

        return $choices;
    }

    /**
     * A submitted choice as the string an option value is compared with
     * (`'1'` and `1` select the same option).
     */
    private function choiceValue(mixed $value): mixed
    {
        return is_scalar($value) ? (string) $value : $value;
    }

    /**
     * Determine whether a field is required given the current form values.
     *
     * A field is required when its `FieldConstraints::$required` is true, or when
     * any attached KIND_REQUIRED_WHEN condition evaluates to true.
     *
     * @param array<string, mixed> $values
     */
    private function isFieldRequired(FieldDefinition $def, array $values): bool
    {
        if ($def->constraints->required || $this->hasCustomNotBlank($def)) {
            return true;
        }

        foreach ($def->conditions as $cond) {
            if ($cond->kind === Condition::KIND_REQUIRED_WHEN && $this->evaluator->evaluate($cond, $values)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a custom rule is a `NotBlank`: it makes the field required, and
     * stands in for the default `NotBlank` so its own message is the one
     * reported.
     */
    private function hasCustomNotBlank(FieldDefinition $def): bool
    {
        foreach ($this->customConstraints($def->attributes) as $constraint) {
            if ($constraint instanceof Assert\NotBlank) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extract the Symfony constraints attached as custom rules.
     *
     * @param array<string, mixed> $attributes
     *
     * @return list<Constraint>
     */
    private function customConstraints(array $attributes): array
    {
        $rules = $attributes['custom_rules'] ?? [];

        if (!is_array($rules)) {
            return [];
        }

        return array_values(array_filter(
            $rules,
            static fn (mixed $rule): bool => $rule instanceof Constraint,
        ));
    }
}
