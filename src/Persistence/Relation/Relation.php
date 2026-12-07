<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Persistence\Relation;

use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;

/**
 * Base for Eloquent-like relationships (OSS, host-agnostic).
 *
 * A relation wraps a query on the RELATED model plus the parent it hangs off.
 * getResults() serves lazy access for one parent; addEagerConstraints()/match()
 * power with()/load() eager loading — one query for a whole batch of parents,
 * then the results matched back onto them, so reads stay O(1) queries per
 * relation instead of N+1.
 *
 * {@see self::getQuery()} answers the related query constrained to the
 * parent, as Eloquent's relation query is: `$post->comments()->getQuery()`
 * reads the comments of that post only, and a parent without its key reads
 * none. Eager loading constrains the unconstrained query to a batch instead.
 *
 * @api
 */
abstract class Relation
{
    /**
     * @param ModelQuery<Model> $query
     */
    public function __construct(
        protected ModelQuery $query,
        protected Model $parent,
    ) {}

    /**
     * Related result(s) for the single parent this relation was built from.
     */
    abstract public function getResults(): mixed;

    /**
     * Constrain the related query to cover a batch of parents (eager loading).
     *
     * @param array<int, Model> $models
     */
    abstract public function addEagerConstraints(array $models): void;

    /**
     * Assign the eager-loaded $results onto their $models under $relation.
     *
     * @param array<int, Model> $models
     * @param array<int, Model> $results
     *
     * @return array<int, Model>
     */
    abstract public function match(array $models, array $results, string $relation): array;

    /**
     * Run the (eager-constrained) related query.
     *
     * @return array<int, Model>
     */
    public function getEager(): array
    {
        return array_values($this->query->get()->all());
    }

    /**
     * A new query for the related rows of this relation's parent, constrained
     * to that parent; a parent without its key gets a query that reads no row.
     * Each call answers a fresh query, so a clause added to one stays there.
     * Or-conditions added by the caller must be grouped in a closure; an
     * ungrouped orWhere() escapes the parent constraint, as in Eloquent.
     *
     * @return ModelQuery<Model>
     */
    public function getQuery(): ModelQuery
    {
        return $this->constrain(clone $this->query);
    }

    /**
     * Add the parent's constraint to the given related query (Eloquent's
     * `addConstraints()`), or a clause that reads no row when the parent has
     * no key.
     *
     * @param ModelQuery<Model> $query
     *
     * @return ModelQuery<Model>
     */
    abstract protected function constrain(ModelQuery $query): ModelQuery;

    /**
     * Unique non-null values of $key across the given models.
     *
     * @param array<int, Model> $models
     *
     * @return array<int, mixed>
     */
    protected function collectKeys(array $models, string $key): array
    {
        $keys = [];
        foreach ($models as $model) {
            $value = $model->getAttribute($key);
            if ($value !== null) {
                $keys[] = $value;
            }
        }

        return array_values(array_unique($keys));
    }
}
