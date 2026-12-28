<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Fixture;

use InvalidArgumentException;
use Middag\Framework\Form\ChoiceContext;
use Middag\Framework\Form\Contract\EntitySourceInterface;

/**
 * A long list that takes no scope and shows nothing before the person types. The
 * last city is of another customer.
 *
 * @internal
 */
final class SearchOnlyCitySource implements EntitySourceInterface
{
    public const int OF_ANOTHER_CUSTOMER = 41;

    public function resolve(ChoiceContext $context, string $search = '', int $limit = 20): array
    {
        $options = [];

        foreach ($this->cities($context) as $id => $name) {
            if ($search !== '' && str_contains($name, $search)) {
                $options[] = ['value' => $id, 'label' => $name];
            }
        }

        return array_slice($options, 0, $limit);
    }

    public function choosable(ChoiceContext $context, array $values): array
    {
        $options = [];

        foreach (array_intersect_key($this->cities($context), array_flip($values)) as $id => $name) {
            $options[] = ['value' => $id, 'label' => $name, 'allowed' => true];
        }

        return $options;
    }

    /**
     * @return array<int, string>
     */
    private function cities(ChoiceContext $context): array
    {
        if ($context->scope !== []) {
            throw new InvalidArgumentException('This source takes no scope.');
        }

        $cities = [];

        for ($id = 1; $id < self::OF_ANOTHER_CUSTOMER; ++$id) {
            $cities[$id] = 'City ' . $id;
        }

        return $cities;
    }
}
