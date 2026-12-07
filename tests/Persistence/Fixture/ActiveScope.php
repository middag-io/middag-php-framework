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

use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Persistence\Scope\Scope;

/**
 * Test fixture: keeps a query to active rows.
 *
 * @internal
 */
final readonly class ActiveScope implements Scope
{
    public function apply(ModelQuery $query, Model $model): void
    {
        $query->where('active', 1);
    }
}
