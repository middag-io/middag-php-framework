<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form\Fixture;

use InvalidArgumentException;
use Middag\Framework\Form\ChoiceContext;
use Middag\Framework\Form\Contract\EntitySourceInterface;

/**
 * Students of two schools of one customer, and one of another customer. The
 * person asking belongs to customer `a`.
 *
 * @internal
 */
final class StudentSource implements EntitySourceInterface
{
    /** @var list<array{id: int, name: string, customer: string, school: int, active: bool}> */
    private const array STUDENTS = [
        ['id' => 10, 'name' => 'Ana', 'customer' => 'a', 'school' => 1, 'active' => true],
        ['id' => 11, 'name' => 'Caio', 'customer' => 'a', 'school' => 1, 'active' => false],
        ['id' => 20, 'name' => 'Bia', 'customer' => 'a', 'school' => 2, 'active' => true],
        ['id' => 30, 'name' => 'Davi', 'customer' => 'b', 'school' => 1, 'active' => true],
    ];

    /** How many times a value was looked up. */
    public int $lookups = 0;

    /** The context of the last lookup. */
    public ?ChoiceContext $asked = null;

    public function resolve(ChoiceContext $context, string $search = '', int $limit = 20): array
    {
        $options = [];

        foreach ($this->readable($context) as $student) {
            if ($student['active'] && ($search === '' || str_contains($student['name'], $search))) {
                $options[] = ['value' => $student['id'], 'label' => $student['name']];
            }
        }

        return array_slice($options, 0, $limit);
    }

    public function choosable(ChoiceContext $context, array $values): array
    {
        ++$this->lookups;
        $this->asked = $context;
        $values = array_map(strval(...), $values);
        $saved = array_map(strval(...), $context->saved);
        $options = [];

        foreach ($this->readable($context) as $student) {
            $id = (string) $student['id'];

            if (in_array($id, $values, true) && ($student['active'] || in_array($id, $saved, true))) {
                $options[] = ['value' => $student['id'], 'label' => $student['name'], 'allowed' => $student['active']];
            }
        }

        return $options;
    }

    /**
     * @return list<array{id: int, name: string, customer: string, school: int, active: bool}>
     */
    private function readable(ChoiceContext $context): array
    {
        $unknown = array_diff(array_keys($context->scope), ['school']);

        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown scope: ' . implode(', ', $unknown));
        }

        $school = $context->scope['school'] ?? null;

        return array_values(array_filter(
            self::STUDENTS,
            static fn (array $student): bool => $student['customer'] === 'a' && ($school === null || $student['school'] === (int) $school),
        ));
    }
}
