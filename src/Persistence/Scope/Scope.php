<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Persistence\Scope;

use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;

/**
 * A global scope, as `Illuminate\Database\Eloquent\Scope`. It runs when a
 * terminal of the query runs, on a clone of the query (FW-013).
 *
 * @api
 */
interface Scope
{
    /**
     * @param ModelQuery<Model> $query
     */
    public function apply(ModelQuery $query, Model $model): void;
}
