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

use Middag\Framework\Form\Schema\SchemaFields;
use Middag\Ui\Block\Contract\LayoutElementInterface;
use Middag\Ui\Condition\Condition;
use Middag\Ui\Form\Contract\FieldInterface;
use Middag\Ui\Form\FieldDefinition;
use Middag\Ui\Shared\Enum\FieldType;

/**
 * Says which fields the conditions of a form hide, for the values received.
 *
 * A field is hidden while its `hiddenWhen()` holds or its `visibleWhen()` does
 * not. When a field declares several of one kind, the last one counts, because
 * it is the only one the screen receives.
 *
 * A hidden field has no value for the others: a field that depends on it is
 * answered as if nothing had been sent for it. When fields depend on each other
 * in a circle and no answer holds, what was received decides, as on the screen.
 *
 * A field that the person cannot change (read-only, or only for display) counts
 * with its default, which is what the form shows, and never with a value sent.
 *
 * @internal
 */
final readonly class FieldVisibility
{
    public function __construct(private ConditionEvaluator $evaluator = new ConditionEvaluator()) {}

    /**
     * The names of the hidden fields, in the order of the schema.
     *
     * @param array<int, FieldInterface|LayoutElementInterface> $schema
     * @param array<string, mixed>                              $values the normalized values
     *
     * @return list<string>
     */
    public function hidden(array $schema, array $values): array
    {
        $rules = [];

        foreach (SchemaFields::flatten($schema) as $field) {
            $def = $field->toDefinition();

            if (self::isFixed($def)) {
                unset($values[$def->name]);

                if ($def->default !== null) {
                    $values[$def->name] = $def->default;
                }
            }

            $rules[] = ['name' => $def->name, 'conditions' => array_column($def->conditions, null, 'kind')];
        }

        $received = $this->hiddenBy($rules, $values);
        $hidden = $received;

        // A chain settles in at most one pass for each field.
        for ($pass = 0; $pass <= count($rules); ++$pass) {
            $next = $this->hiddenBy($rules, array_diff_key($values, array_flip($hidden)));

            if ($next === $hidden) {
                return $hidden;
            }

            $hidden = $next;
        }

        return $received;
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
     * A name that the schema has twice is hidden when both fields are.
     *
     * @param list<array{name: string, conditions: array<string, Condition>}> $rules
     * @param array<string, mixed>                                            $values
     *
     * @return list<string>
     */
    private function hiddenBy(array $rules, array $values): array
    {
        $hidden = [];

        foreach ($rules as ['name' => $name, 'conditions' => $conditions]) {
            $hiddenWhen = $conditions[Condition::KIND_HIDDEN_WHEN] ?? null;
            $visibleWhen = $conditions[Condition::KIND_VISIBLE_WHEN] ?? null;

            $isHidden = ($hiddenWhen instanceof Condition && $this->evaluator->evaluate($hiddenWhen, $values))
                || ($visibleWhen instanceof Condition && !$this->evaluator->evaluate($visibleWhen, $values));

            $hidden[$name] = $isHidden && ($hidden[$name] ?? true);
        }

        return array_keys(array_filter($hidden));
    }
}
