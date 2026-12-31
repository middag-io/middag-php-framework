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
use Middag\Framework\Form\Schema\ChoiceDeclaration;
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
 * - the limit of every text and list ({@see ServerConstraints::limits()}): 10,000
 *   characters and 1,000 items when the field says no other. A value over it is
 *   reported alone;
 * - the bounds and shape the field declares ({@see ServerConstraints::forField()}):
 *   number `min`/`max`/`step`, text length, `pattern` (no delimiters, tested
 *   against the whole value), file `maxSize` and `accept`; and the date
 *   `min`/`max`/`step`, which exist on the server only. A date or date-time
 *   is ISO 8601 ({@see ServerConstraints::parseDate()}); without an offset it
 *   is read in the input time zone of the bound
 *   {@see InputTimeZoneProviderInterface} (UTC without one);
 * - the custom Symfony constraints attached with `AbstractField::rule()`;
 * - a field of choice (select, native select, multiselect, radio, autocomplete
 *   and entity picker) accepts only what may be chosen (`Choice`, compared as
 *   strings): what its source answers for the scope of the field, or what is in
 *   its list, static or loaded. A field that has none of these accepts no
 *   value, unless it carries a `Choice` rule of its own, alone or inside
 *   another rule, which is then its list. The list of an enum property of a DTO
 *   is its cases. What the form says that the record already holds (`saved()`) is
 *   accepted as it is, unless the field asks for another choice
 *   (`mustChooseAgain()`). Tags are typed by the person and are not checked.
 *
 * An optional field with an empty value is skipped entirely, mirroring Symfony's
 * own treatment of null/empty for length and regex constraints and keeping
 * comparison constraints from firing on an empty string. A read-only field is
 * not validated: its posted value is discarded. A field that `disabledWhen()` turns
 * off is not required. Neither is a field validated that its
 * conditions hide ({@see FieldVisibility}): it is not required, and a condition
 * of another field reads it as not sent.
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
        private ?EntitySourceRegistry $sources = null,
    ) {}

    /**
     * Validate the given values against the schema.
     *
     * Give them as they were sent: the conditions read what was typed, and the
     * rules read what it becomes ({@see InputNormalizer}).
     *
     * @param array<int, FieldInterface|LayoutElementInterface> $schema
     * @param array<string, mixed>                              $values
     *
     * @return array<string, FieldMessage|list<FieldMessage>>
     */
    public function validate(array $schema, array $values): array
    {
        $errors = [];
        $visibility = new FieldVisibility($this->evaluator, $this->normalizer);
        $hiddenNames = $visibility->hidden($schema, $values);
        $onTheScreen = $visibility->valuesOnTheScreen($schema, $values, $hiddenNames);
        $hidden = array_flip($hiddenNames);
        $values = array_diff_key($this->normalizer->normalize($schema, $values), $hidden);

        foreach (SchemaFields::flatten($schema) as $field) {
            $def = $field->toDefinition();

            // Nobody sees the field, so nothing is asked for it, and what was
            // sent for it is left out.
            if (isset($hidden[$def->name])) {
                continue;
            }

            // A read-only value is discarded, so there is nothing to validate.
            if (($def->attributes['readonly'] ?? false) === true) {
                continue;
            }

            $value = $values[$def->name] ?? null;
            // Nobody can fill a field that is turned off, so it is not asked for.
            $isOff = $this->holds($def, Condition::KIND_DISABLED_WHEN, $onTheScreen);
            $isRequired = !$isOff && $this->isFieldRequired($def, $onTheScreen);

            // Optional + empty: nothing to validate.
            if (!$isRequired && (in_array($value, [null, '', []], true) || ($isOff && $value === false))) {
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
     * they cannot read.
     *
     * @return list<ConstraintViolationInterface>
     */
    private function violationsFor(FieldDefinition $def, mixed $value, bool $isRequired): array
    {
        $custom = $this->customConstraints($def->attributes);
        $overLimit = [...$this->validator->validate($value, ServerConstraints::limits($def, $value, $custom))];

        // Nothing else reads a value that is too large, neither a source of
        // options nor a rule.
        if ($overLimit !== []) {
            return $overLimit;
        }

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

        $kept = ChoiceDeclaration::kept($def, $value);

        if ($custom !== []) {
            // The rules of an enum property are written for its cases.
            $keptByTheRules = array_map(static fn (int|string $entry): mixed => ChoiceDeclaration::enumCase($def, $entry) ?? $entry, $kept);

            foreach ($this->validator->validate(ChoiceDeclaration::enumCase($def, $value) ?? $value, ChoiceDeclaration::keeping($custom, $keptByTheRules)) as $violation) {
                if (!ChoiceDeclaration::refusesOnlyAKeptValue($violation, $keptByTheRules)) {
                    $violations[] = $violation;
                }
            }
        }

        if ($violations === [] && in_array($def->type, [FieldType::Date, FieldType::DateTime], true)) {
            $zone = $this->timeZones?->inputTimeZone();
            $date = ServerConstraints::parseDate($def->type, $value, $zone);
            $bounds = $date instanceof DateTimeImmutable ? ServerConstraints::dateConstraints($def, $zone) : [];

            if ($bounds !== []) {
                array_push($violations, ...$this->validator->validate($date, $bounds));
            }
        }

        array_push($violations, ...$this->choiceViolations($def, $value, $kept));

        return $violations;
    }

    /**
     * The violation of a value that may not be chosen. It is the same one for a
     * value that does not exist and for one of another scope or person.
     *
     * @param list<int|string> $kept what the record already holds, which is not checked
     *
     * @return list<ConstraintViolationInterface>
     */
    private function choiceViolations(FieldDefinition $def, mixed $value, array $kept): array
    {
        if (!ChoiceDeclaration::isChoice($def->type)) {
            return [];
        }

        // There is nothing to check in an entry that came empty, or as it was.
        $chosen = array_values(array_filter(
            is_array($value) ? $value : [$value],
            static fn (mixed $entry): bool => $entry !== null && $entry !== '' && !in_array($entry, $kept, true),
        ));

        if ($chosen === []) {
            return [];
        }

        $choices = $this->allowedChoices($def, $chosen);

        if ($choices === null) {
            return [];
        }

        $chosen = array_map($this->choiceValue(...), $chosen);

        return [...(is_array($value)
            ? $this->validator->validate($chosen, [new Assert\Choice(choices: $choices, multiple: true)])
            : $this->validator->validate($chosen[0], [new Assert\Choice(choices: $choices)]))];
    }

    /**
     * What a field of choice accepts, as the strings the renderer sends: of
     * the chosen values, the ones its source allows, or else its list. A field
     * with no source and no list accepts nothing. Null when a `Choice` rule of
     * the field is its list: the rule has already run, or runs on the object of
     * the DTO when only the object can read the list.
     *
     * @param non-empty-list<mixed> $chosen
     *
     * @return null|list<string>
     */
    private function allowedChoices(FieldDefinition $def, array $chosen): ?array
    {
        $source = ChoiceDeclaration::sourceKey($def);

        if ($source !== null) {
            return $this->allowedBySource($source, ChoiceDeclaration::context($def), $chosen);
        }

        $listed = ChoiceDeclaration::listedValues($def);

        if ($listed !== null) {
            return $listed;
        }

        $checkedByARule = ($def->attributes['choice_of_the_object'] ?? false) === true
            || ChoiceDeclaration::hasRule($this->customConstraints($def->attributes));

        return $checkedByARule ? null : [];
    }

    /**
     * @param non-empty-list<mixed> $chosen
     *
     * @return list<string>
     */
    private function allowedBySource(string $source, ChoiceContext $context, array $chosen): array
    {
        $ids = array_values(array_filter($chosen, static fn (mixed $entry): bool => is_int($entry) || is_string($entry)));

        if ($ids === [] || !$this->sources instanceof EntitySourceRegistry || !$this->sources->has($source)) {
            return [];
        }

        $allowed = [];

        foreach ($this->sources->choosable($source, $context, $ids) as $option) {
            if ($option['allowed'] && is_scalar($option['value'])) {
                $allowed[] = (string) $option['value'];
            }
        }

        return $allowed;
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
     * its last KIND_REQUIRED_WHEN condition evaluates to true: the screen receives
     * one of each kind.
     *
     * @param array<string, mixed> $values
     */
    private function isFieldRequired(FieldDefinition $def, array $values): bool
    {
        if ($def->constraints->required || $this->hasCustomNotBlank($def)) {
            return true;
        }

        return $this->holds($def, Condition::KIND_REQUIRED_WHEN, $values);
    }

    /**
     * Whether the last condition of a kind holds: the screen receives one of each.
     *
     * @param array<string, mixed> $values
     */
    private function holds(FieldDefinition $def, string $kind, array $values): bool
    {
        $last = null;

        foreach ($def->conditions as $cond) {
            if ($cond->kind === $kind) {
                $last = $cond;
            }
        }

        return $last instanceof Condition && $this->evaluator->evaluate($last, $values);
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
