<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form\Schema;

use BackedEnum;
use Closure;
use Middag\Framework\Form\ChoiceContext;
use Middag\Ui\Form\FieldDefinition;
use Middag\Ui\Shared\Enum\FieldType;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Composite;
use Symfony\Component\Validator\ConstraintViolationInterface;

/**
 * What a field of choice declares: its source, its list and the context of the
 * person's choice. Everything here was written by the form on the server.
 *
 * @internal
 */
final class ChoiceDeclaration
{
    private function __construct() {}

    /**
     * Whether the value of this type is chosen from a list. Tags are typed by
     * the person, so they are not.
     */
    public static function isChoice(FieldType $type): bool
    {
        return in_array($type, [
            FieldType::Select,
            FieldType::NativeSelect,
            FieldType::Multiselect,
            FieldType::Radio,
            FieldType::Autocomplete,
            FieldType::EntityPicker,
        ], true);
    }

    /**
     * Whether the rules hold a `Choice`, alone or inside another one such as
     * `All`, `Sequentially` or a `Compound` of the application: a DTO field has
     * no other way to declare its options.
     *
     * @param array<Constraint> $rules
     */
    public static function hasRule(array $rules): bool
    {
        foreach ($rules as $rule) {
            if ($rule instanceof Choice || ($rule instanceof Composite && self::hasRule($rule->getNestedConstraints()))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The case that a sent value stands for, when the list of the field is an
     * enum; null when it is not, or when no case has the value.
     */
    public static function enumCase(FieldDefinition $definition, mixed $value): ?BackedEnum
    {
        $enum = $definition->attributes['enum'] ?? null;

        if (!is_string($enum) || !is_a($enum, BackedEnum::class, true) || !is_scalar($value)) {
            return null;
        }

        foreach ($enum::cases() as $case) {
            if ((string) $case->value === (string) $value) {
                return $case;
            }
        }

        return null;
    }

    /**
     * The key of the registered source, or null when the field names none.
     */
    public static function sourceKey(FieldDefinition $definition): ?string
    {
        $key = $definition->attributes['source_key'] ?? $definition->attributes['source'] ?? null;

        return is_string($key) && $key !== '' ? $key : null;
    }

    public static function context(FieldDefinition $definition): ChoiceContext
    {
        $scope = $definition->attributes['scope'] ?? [];
        $saved = $definition->attributes['saved'] ?? [];

        return new ChoiceContext(
            $definition->name,
            is_array($scope) ? $scope : [],
            is_array($saved) ? array_values($saved) : [],
        );
    }

    /**
     * Of the values received, the ones that the record already holds, which the
     * form accepts as they are. None when the field asks for another choice.
     *
     * @return list<int|string>
     */
    public static function kept(FieldDefinition $definition, mixed $value): array
    {
        if (!self::isChoice($definition->type) || ($definition->attributes['must_choose_again'] ?? false) === true) {
            return [];
        }

        $saved = array_map(strval(...), self::context($definition)->saved);

        return array_values(array_filter(
            is_array($value) ? $value : [$value],
            static fn (mixed $entry): bool => (is_int($entry) || is_string($entry)) && in_array((string) $entry, $saved, true),
        ));
    }

    /**
     * The rules of a field, whose `Choice` also takes the values to keep. Only
     * the values are added, so the limits of the rule still count them.
     *
     * @param list<Constraint> $rules
     * @param list<mixed>      $kept
     *
     * @return list<Constraint>
     */
    public static function keeping(array $rules, array $kept): array
    {
        if ($kept === []) {
            return $rules;
        }

        return array_map(static function (Constraint $rule) use ($kept): Constraint {
            if (!$rule instanceof Choice || !$rule->match) {
                return $rule;
            }

            $choices = is_callable($rule->callback) ? ($rule->callback)() : $rule->choices;

            if (!is_array($choices)) {
                return $rule;
            }

            $wider = clone $rule;
            $wider->callback = null;
            $wider->choices = [...array_values($choices), ...$kept];

            return $wider;
        }, $rules);
    }

    /**
     * Whether a violation only says that a value to keep is not in the list of
     * a `Choice` that is inside another rule, such as `All`.
     *
     * @param list<mixed> $kept
     */
    public static function refusesOnlyAKeptValue(ConstraintViolationInterface $violation, array $kept): bool
    {
        $rule = $violation->getConstraint();

        // A `Choice` of a whole list stops at the first value, so what comes after
        // it was not read.
        return $rule instanceof Choice && $rule->match && !$rule->multiple
            && $violation->getCode() === Choice::NO_SUCH_CHOICE_ERROR
            && in_array($violation->getInvalidValue(), $kept, true);
    }

    /**
     * The values of the list, as the strings the renderer sends them as; null
     * when the field declares no list. A loader (`optionsFrom()`) is run, and
     * wins over the static options, as when the field is rendered. An option that
     * the form marks with `allowed: false` is only shown, so it is not here.
     *
     * @return null|list<string>
     */
    public static function listedValues(FieldDefinition $definition): ?array
    {
        $loader = $definition->attributes['options_loader'] ?? null;
        $loaded = $loader instanceof Closure ? $loader() : null;
        $options = is_array($loaded) ? $loaded : $definition->options;

        if ($options === [] && !is_array($loaded)) {
            return null;
        }

        $values = [];

        foreach ($options as $key => $option) {
            if (is_array($option) && ($option['allowed'] ?? true) === false) {
                continue;
            }

            $values[] = is_array($option) && isset($option['value'], $option['label']) && is_scalar($option['value'])
                ? (string) $option['value']
                : (string) $key;
        }

        return $values;
    }
}
