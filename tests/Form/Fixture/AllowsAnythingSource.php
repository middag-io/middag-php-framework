<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form\Fixture;

use Middag\Framework\Form\ChoiceContext;
use Middag\Framework\Form\Contract\EntitySourceInterface;

/**
 * Allows every value, for a test that looks at something else.
 *
 * @internal
 */
final class AllowsAnythingSource implements EntitySourceInterface
{
    public function resolve(ChoiceContext $context, string $search = '', int $limit = 20): array
    {
        return [];
    }

    public function choosable(ChoiceContext $context, array $values): array
    {
        return array_map(static fn (int|string $value): array => ['value' => $value, 'label' => (string) $value, 'allowed' => true], $values);
    }
}
