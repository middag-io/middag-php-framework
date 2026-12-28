<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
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
     * The values of the list, as the strings the renderer sends them as; null
     * when the field declares no list. A loader (`optionsFrom()`) is run, and
     * wins over the static options, as when the field is rendered.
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
            $values[] = is_array($option) && isset($option['value'], $option['label']) && is_scalar($option['value'])
                ? (string) $option['value']
                : (string) $key;
        }

        return $values;
    }
}
