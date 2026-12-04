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

use Middag\Framework\Form\Contract\FormValidatorInterface;
use Middag\Framework\Http\Request\ValidationErrorBag;
use Middag\Framework\Translation\Contract\TranslatorInterface;
use Middag\Framework\Translation\SymfonyTranslatorAdapter;
use Middag\Ui\Block\Contract\LayoutElementInterface;
use Middag\Ui\Condition\Condition;
use Middag\Ui\Form\Contract\FieldInterface;
use Middag\Ui\Form\FieldDefinition;
use Middag\Ui\Form\FieldMessage;
use Middag\Ui\Shared\Enum\FieldType;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Validates form values against a schema of fields using the Symfony Validator.
 *
 * Walks the schema (flattening layout elements) and, for each field, derives the
 * Symfony constraints from the typed `FieldConstraints` and the untyped attribute
 * bag: required (NotBlank, static or condition-based), max/min/pattern
 * (interpreted by field type — numeric value vs string length), plus any custom
 * Symfony constraint attached via `AbstractField::rule()`. A custom `NotBlank`
 * rule makes the field required and replaces the default one. Before the
 * custom constraints run, a string submitted to an INT, FLOAT or CHECKBOX field is
 * converted to that type when it can be (`'42'` becomes `42`), as
 * `#[MapRequestPayload]` does, so a `Type('integer')` rule accepts a form post.
 *
 * A select, native select, radio or multiselect with static options only
 * accepts their values (Symfony's `Choice`, `multiple` for the multiselect;
 * compared as strings). Options from a loader are not checked here. A field
 * that takes one value (text, number, single choice, hidden...) reports an
 * array or object as a type error instead of validating it.
 *
 * An optional field with an empty value is skipped entirely, mirroring Symfony's
 * own treatment of null/empty for length and regex constraints and keeping
 * comparison constraints from firing on an empty string.
 *
 * Returns per-field errors as ui {@see FieldMessage}s: one when there is
 * exactly one error, or a list when several constraints are violated. Each
 * carries the violation message (already translated when a translator is
 * configured) next to the same key, domain and params the request validation
 * path emits ({@see ValidationErrorBag::messageFor()}).
 *
 * @internal
 */
final readonly class FormValidator implements FormValidatorInterface
{
    /**
     * Field types whose value is one scalar.
     *
     * @var list<FieldType>
     */
    private const array SINGLE_VALUE_TYPES = [
        FieldType::Text,
        FieldType::Textarea,
        FieldType::Password,
        FieldType::Otp,
        FieldType::Email,
        FieldType::Url,
        FieldType::Int,
        FieldType::Float,
        FieldType::Select,
        FieldType::NativeSelect,
        FieldType::Radio,
        FieldType::Hidden,
    ];

    public function __construct(
        private ConditionEvaluator $evaluator,
        private ?TranslatorInterface $translator = null,
        private ValidationErrorBag $errorBag = new ValidationErrorBag(),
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
        $validator = $this->buildValidator();

        foreach ($this->flattenFields($schema) as $field) {
            $def = $field->toDefinition();
            $value = $values[$def->name] ?? null;
            $isRequired = $this->isFieldRequired($def, $values);

            // Optional + empty: nothing to validate.
            if (!$isRequired && ($value === null || $value === '')) {
                continue;
            }

            $messages = [];

            foreach ($this->violationsFor($validator, $def, $value, $isRequired) as $violation) {
                $messages[] = $this->fieldMessage($violation);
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
     * A field that takes one value refuses an array (or object) with a single
     * type error, so length, pattern and choice checks never see it. A
     * select, native select, radio or multiselect with static options also
     * refuses a value outside them (Symfony's `Choice`).
     *
     * @return list<ConstraintViolationInterface>
     */
    private function violationsFor(ValidatorInterface $validator, FieldDefinition $def, mixed $value, bool $isRequired): array
    {
        if ($value !== null && !is_scalar($value) && in_array($def->type, self::SINGLE_VALUE_TYPES, true)) {
            return [...$validator->validate($value, [new Assert\Type('scalar')])];
        }

        $violations = [];
        $constraints = $this->constraintsFor($def, $isRequired);

        if ($constraints !== []) {
            array_push($violations, ...$validator->validate($value, $constraints));
        }

        $custom = $this->customConstraints($def->attributes);

        if ($custom !== []) {
            array_push($violations, ...$validator->validate($this->typedValue($def, $value), $custom));
        }

        $choices = $this->allowedChoices($def);

        if ($choices === null || $value === null || $value === '') {
            return $violations;
        }

        if ($def->type === FieldType::Multiselect) {
            $choice = is_array($value)
                ? $validator->validate(array_map($this->choiceValue(...), $value), [new Assert\Choice(choices: $choices, multiple: true)])
                : $validator->validate($value, [new Assert\Type('array')]);
        } else {
            $choice = $validator->validate($this->choiceValue($value), [new Assert\Choice(choices: $choices)]);
        }

        array_push($violations, ...$choice);

        return $violations;
    }

    /**
     * A submitted string as the field's type, the way `#[MapRequestPayload]`
     * converts it before validating: an integer string for an INT field, a
     * numeric string for a FLOAT field and a boolean string for a CHECKBOX
     * field. A value that does not convert is left as submitted, so a type
     * constraint reports it.
     */
    private function typedValue(FieldDefinition $def, mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }

        return match ($def->type) {
            FieldType::Int => preg_match('/^-?\d++$/', $value) === 1 ? (int) $value : $value,
            FieldType::Float => is_numeric($value) ? (float) $value : $value,
            FieldType::Checkbox => filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $value,
            default => $value,
        };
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
     * The violation as a structured message: the resolved violation message as
     * the fallback, with the key, domain and params of the request validation
     * path.
     */
    private function fieldMessage(ConstraintViolationInterface $violation): FieldMessage
    {
        $translatable = $this->errorBag->messageFor($violation);

        return new FieldMessage((string) $violation->getMessage(), $translatable->key, $translatable->domain, $translatable->params);
    }

    /**
     * Build the Symfony validator, routing violation messages through the host
     * translator (domain `validators`) when one is configured. Without a
     * translator the default English messages are returned unchanged.
     */
    private function buildValidator(): ValidatorInterface
    {
        if (!$this->translator instanceof TranslatorInterface) {
            return Validation::createValidator();
        }

        return Validation::createValidatorBuilder()
            ->setTranslator(new SymfonyTranslatorAdapter($this->translator))
            ->setTranslationDomain('validators')
            ->getValidator();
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
     * Build the Symfony constraints for a field.
     *
     * `max`/`min` bound the numeric value for INT/FLOAT fields and the string
     * length for every other type; `pattern` applies to non-numeric fields only.
     * Custom Symfony constraints carried in `attributes['custom_rules']` are
     * validated separately, against the typed value ({@see self::typedValue()}).
     *
     * @return list<Constraint>
     */
    private function constraintsFor(FieldDefinition $def, bool $isRequired): array
    {
        $constraints = [];

        if ($isRequired && !$this->hasCustomNotBlank($def)) {
            $constraints[] = new Assert\NotBlank();
        }

        $isNumericField = in_array($def->type, [FieldType::Int, FieldType::Float], true);
        $attributes = $def->attributes;

        if (isset($attributes['max'])) {
            $constraints[] = $isNumericField
                ? new Assert\LessThanOrEqual($attributes['max'])
                : new Assert\Length(max: (int) $attributes['max']);
        }

        if (isset($attributes['min'])) {
            $constraints[] = $isNumericField
                ? new Assert\GreaterThanOrEqual($attributes['min'])
                : new Assert\Length(min: (int) $attributes['min']);
        }

        if (!$isNumericField && isset($attributes['pattern'])) {
            $constraints[] = new Assert\Regex((string) $attributes['pattern']);
        }

        return $constraints;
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

    /**
     * Recursively flatten schema items into a list of fields only.
     *
     * @param array<int, FieldInterface|LayoutElementInterface> $items
     *
     * @return array<int, FieldInterface>
     */
    private function flattenFields(array $items): array
    {
        $out = [];

        foreach ($items as $item) {
            if ($item instanceof FieldInterface) {
                $out[] = $item;
            } elseif ($item instanceof LayoutElementInterface) {
                array_push($out, ...$this->flattenFields($item->children()));
            }
        }

        return $out;
    }
}
