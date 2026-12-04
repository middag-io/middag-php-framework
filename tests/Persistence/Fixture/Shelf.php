<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence\Fixture;

use Middag\Framework\Persistence\Collection;

/**
 * A model-specific collection returned by {@see ShelvedBook::newCollection()}.
 *
 * @extends Collection<int, ShelvedBook>
 *
 * @internal
 */
final class Shelf extends Collection
{
    /**
     * @return list<mixed>
     */
    public function titles(): array
    {
        return array_values($this->pluck('title')->all());
    }
}
