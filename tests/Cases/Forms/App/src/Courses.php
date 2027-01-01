<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Forms\App\src;

use Middag\Framework\Form\ChoiceContext;
use Middag\Framework\Form\Contract\EntitySourceInterface;

/** The courses of one customer. */
final class Courses implements EntitySourceInterface
{
    public function resolve(ChoiceContext $context, string $search = '', int $limit = 20): array
    {
        return [];
    }

    public function choosable(ChoiceContext $context, array $values): array
    {
        $own = array_filter($values, static fn (int|string $id): bool => (World::$courses[$id] ?? null) === $context->scope['customer']);

        return array_map(static fn (int|string $id): array => ['value' => $id, 'label' => "Course {$id}", 'allowed' => true], array_values($own));
    }
}
