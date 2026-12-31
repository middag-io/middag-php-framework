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

use Middag\Framework\Form\Input\InputNormalizer;
use Middag\Framework\Form\Schema\SchemaFields;
use Middag\Ui\Block\Contract\LayoutElementInterface;
use Middag\Ui\Condition\Condition;
use Middag\Ui\Form\Contract\FieldInterface;
use Middag\Ui\Form\FieldDefinition;
use Middag\Ui\Shared\Enum\FieldType;

/**
 * Says which fields the conditions of a form hide, for what was received, and
 * the values that the conditions read.
 *
 * A field is hidden while its `hiddenWhen()` holds or its `visibleWhen()` does
 * not. When a field declares several of one kind, the last one counts, because
 * it is the only one the screen receives.
 *
 * The answer is the one the screen gave, so that a field the person saw and
 * filled is never left out:
 *
 * - An empty field has the value that the screen keeps for it: `''` for a text
 *   or a choice, null for a number, false for a box, and no entries for a list.
 *   It arrives as null, so the kind of the field says which.
 * - A text is read as it was typed, before the spaces around it are taken off.
 * - A hidden field has no value for the others. The screen, which still holds
 *   it, does not send it: then nobody here knows the answer, and a field that
 *   depends on it and was sent is a field that the screen showed.
 *
 * When fields depend on each other in a circle and no answer holds, what was
 * received decides, as on the screen.
 *
 * A field that the person cannot change (read-only, or only for display) counts
 * with its default, which is what the form shows, and never with a value sent.
 *
 * @internal
 */
final readonly class FieldVisibility
{
    public function __construct(
        private ConditionEvaluator $evaluator = new ConditionEvaluator(),
        private InputNormalizer $normalizer = new InputNormalizer(),
    ) {}

    /**
     * The names of the hidden fields, in the order of the schema.
     *
     * @param array<int, FieldInterface|LayoutElementInterface> $schema
     * @param array<string, mixed>                              $received the values as they were sent
     *
     * @return list<string>
     */
    public function hidden(array $schema, array $received): array
    {
        $values = $this->valuesOnTheScreen($schema, $received);
        $rules = [];

        foreach (SchemaFields::flatten($schema) as $field) {
            $def = $field->toDefinition();
            $rules[] = ['name' => $def->name, 'conditions' => array_column($def->conditions, null, 'kind')];
        }

        $first = $this->hiddenBy($rules, $values, $received, []);
        $hidden = $first;

        // A chain settles in at most one pass for each field.
        for ($pass = 0; $pass <= count($rules); ++$pass) {
            $read = $this->valuesOnTheScreen($schema, $received, $hidden);
            $next = $this->hiddenBy($rules, $read, $received, $hidden);

            if ($next === $hidden) {
                return $hidden;
            }

            $hidden = $next;
        }

        return $first;
    }

    /**
     * The values as the screen holds them, with the hidden fields empty.
     *
     * @param array<int, FieldInterface|LayoutElementInterface> $schema
     * @param array<string, mixed>                              $received the values as they were sent
     * @param list<string>                                      $hidden
     *
     * @return array<string, mixed>
     */
    public function valuesOnTheScreen(array $schema, array $received, array $hidden = []): array
    {
        $values = $this->normalizer->normalize($schema, $received);

        foreach (SchemaFields::flatten($schema) as $field) {
            $def = $field->toDefinition();
            $value = $values[$def->name] ?? null;
            $typed = InputNormalizer::lineBreaks($def->type, $received[$def->name] ?? null);

            if (self::isFixed($def)) {
                $value = $def->default;
            } elseif (in_array($def->name, $hidden, true)) {
                $value = null;
            } elseif (is_string($typed) && $typed !== '' && ($value === null || is_string($value))) {
                $value = $typed;
            }

            $values[$def->name] = $value ?? self::emptyOnTheScreen($def->type);
        }

        return $values;
    }

    /**
     * Whether the person cannot change the field: read-only, or only for display.
     */
    public static function isFixed(FieldDefinition $def): bool
    {
        return ($def->attributes['readonly'] ?? false) === true
            || $def->type === FieldType::Static
            || $def->type === FieldType::Header;
    }

    /**
     * What the screen keeps for a field that has no value.
     *
     * @return null|array{}|false|string
     */
    private static function emptyOnTheScreen(FieldType $type): array|false|string|null
    {
        return match ($type) {
            FieldType::Int, FieldType::Float, FieldType::Slider, FieldType::Duration => null,
            FieldType::Checkbox, FieldType::Switch => false,
            FieldType::Multiselect, FieldType::Tags => [],
            default => '',
        };
    }

    /**
     * A name that the schema has twice is hidden when both fields are.
     *
     * @param list<array{name: string, conditions: array<string, Condition>}> $rules
     * @param array<string, mixed>                                            $values
     * @param array<string, mixed>                                            $received
     * @param list<string>                                                    $alreadyHidden
     *
     * @return list<string>
     */
    private function hiddenBy(array $rules, array $values, array $received, array $alreadyHidden): array
    {
        $hidden = [];

        foreach ($rules as ['name' => $name, 'conditions' => $conditions]) {
            $wasSent = array_key_exists($name, $received);
            $isHidden = false;

            foreach ([Condition::KIND_HIDDEN_WHEN => true, Condition::KIND_VISIBLE_WHEN => false] as $kind => $hides) {
                $condition = $conditions[$kind] ?? null;

                if (!$condition instanceof Condition) {
                    continue;
                }

                $isUnknown = in_array($condition->field, $alreadyHidden, true) && !array_key_exists($condition->field, $received);

                if ($isUnknown && $wasSent) {
                    continue;
                }

                $isHidden = $isHidden || $this->evaluator->evaluate($condition, $values) === $hides;
            }

            $hidden[$name] = $isHidden && ($hidden[$name] ?? true);
        }

        return array_keys(array_filter($hidden));
    }
}
