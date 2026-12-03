<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form\Renderer;

use Middag\Framework\Form\Renderer\InertiaFieldMapper;
use Middag\Ui\Condition\Condition;
use Middag\Ui\Form\FieldConstraints;
use Middag\Ui\Form\FieldDefinition;
use Middag\Ui\Form\FormCondition;
use Middag\Ui\Form\FormFieldNode;
use Middag\Ui\Shared\Enum\ConditionOperator;
use Middag\Ui\Shared\Enum\FieldType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Checks the mapper output against the schema `middag-io/ui` publishes: the
 * condition operators it sends are in the `FormCondition.operator` enum, and
 * the duration props it sends are declared on the `duration` branch of
 * `FormFieldNode`.
 *
 * @internal
 */
#[CoversClass(InertiaFieldMapper::class)]
final class InertiaFieldMapperSchemaTest extends TestCase
{
    #[Test]
    public function everySentOperatorIsInTheFormConditionEnum(): void
    {
        $schema = FormCondition::jsonSchema();
        self::assertIsArray($schema['properties'] ?? null);
        $enum = $schema['properties']['operator']['enum'] ?? null;
        self::assertIsArray($enum);

        $mapper = new InertiaFieldMapper();
        foreach (ConditionOperator::cases() as $operator) {
            $props = $mapper->map($this->def(FieldType::Text, conditions: [
                new Condition('x', $operator, 'v', Condition::KIND_HIDDEN_WHEN),
            ]))['props'];

            self::assertContains($props['hidden_when']['operator'], $enum, $operator->name);
        }
    }

    #[Test]
    public function durationPropsAreDeclaredOnTheDurationBranch(): void
    {
        $declared = $this->durationBranchProperties();
        self::assertArrayHasKey('units', $declared);
        self::assertArrayHasKey('defaultUnit', $declared);

        $props = (new InertiaFieldMapper())->map($this->def(FieldType::Duration, attributes: [
            'units' => [60, 3600],
            'default_unit' => 60,
        ]))['props'];

        foreach (['units', 'defaultUnit'] as $key) {
            self::assertArrayHasKey($key, $props);
        }
        self::assertGreaterThanOrEqual(1, count($props['units']));
        self::assertGreaterThanOrEqual(1, $props['defaultUnit']);
    }

    /**
     * The extra `props` properties the `duration` branch declares next to
     * `FieldPropsBase`.
     *
     * @return array<string, mixed>
     */
    private function durationBranchProperties(): array
    {
        $schema = FormFieldNode::jsonSchema();
        self::assertIsArray($schema['oneOf'] ?? null);

        foreach ($schema['oneOf'] as $branch) {
            if (!is_array($branch) || ($branch['properties']['component']['const'] ?? null) !== FieldType::Duration->value) {
                continue;
            }

            foreach ($branch['properties']['props']['allOf'] ?? [] as $part) {
                if (is_array($part) && isset($part['properties']) && is_array($part['properties'])) {
                    return $part['properties'];
                }
            }
        }

        self::fail('FormFieldNode declares no duration branch with its own props');
    }

    /**
     * @param array<string, mixed> $attributes
     * @param list<Condition>      $conditions
     */
    private function def(FieldType $type, array $attributes = [], array $conditions = []): FieldDefinition
    {
        return new FieldDefinition(
            name: 'f',
            type: $type,
            label: null,
            help: null,
            default: null,
            constraints: new FieldConstraints(),
            attributes: $attributes,
            conditions: $conditions,
            options: [],
        );
    }
}
