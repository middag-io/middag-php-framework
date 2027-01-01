<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Form\ChoiceContext;
use Middag\Framework\Form\Contract\EntitySourceInterface;

/**
 * Answers with every record it has, whoever asks and whatever the scope, and
 * checks only the first 20 values.
 *
 * @internal
 */
final class IgnoresTheScopeSource implements EntitySourceInterface
{
    private const array RECORDS = [10 => 'Ana', 11 => 'Caio', 20 => 'Bia', 30 => 'Davi'];

    public function resolve(ChoiceContext $context, string $search = '', int $limit = 20): array
    {
        $options = [];

        foreach (self::RECORDS as $id => $name) {
            $options[] = ['value' => $id, 'label' => $name];
        }

        return array_slice($options, 0, $limit);
    }

    public function choosable(ChoiceContext $context, array $values): array
    {
        $options = [];

        foreach (array_slice($values, 0, 20) as $value) {
            if (isset(self::RECORDS[(int) $value])) {
                $options[] = ['value' => $value, 'label' => self::RECORDS[(int) $value], 'allowed' => true];
            }
        }

        return $options;
    }
}
