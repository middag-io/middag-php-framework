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

use Middag\Framework\Persistence\Collection;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;

/**
 * Many-to-many through a pivot table (e.g. Book belongsToMany Topic via the
 * book_topic pivot). The related query joins the pivot and also selects the
 * parent-side pivot key so eager-loaded rows can be grouped back per parent.
 *
 * @api
 */
final class BelongsToMany extends Relation
{
    /**
     * @param ModelQuery<Model> $query
     */
    public function __construct(
        ModelQuery $query,
        Model $parent,
        private readonly string $table,
        private readonly string $foreignPivotKey,
        private readonly string $relatedPivotKey,
        private readonly string $parentKey,
        private readonly string $relatedKey,
    ) {
        parent::__construct($query, $parent);
    }

    /**
     * @return Collection<int, Model>
     */
    public function getResults(): Collection
    {
        $key = $this->parent->getAttribute($this->parentKey);

        if ($key === null) {
            return $this->query->getModel()->newCollection();
        }

        // getQuery() constrains a fresh clone each call: the relation's own query
        // stays unconstrained for eager loading, so getResults() can run any
        // number of times (Eloquent builds a new Relation per access).
        return $this->getQuery()->get();
    }

    public function addEagerConstraints(array $models): void
    {
        $this->baseQuery()->whereIn($this->qualifiedForeignPivotKey(), $this->collectKeys($models, $this->parentKey));
    }

    public function match(array $models, array $results, string $relation): array
    {
        $grouped = [];
        foreach ($results as $result) {
            $grouped[(string) $result->getAttribute($this->foreignPivotKey)][] = $result;
        }

        foreach ($models as $model) {
            $model->setRelation($relation, $this->query->getModel()->newCollection($grouped[(string) $model->getAttribute($this->parentKey)] ?? []));
        }

        return $models;
    }

    protected function constrain(ModelQuery $query): ModelQuery
    {
        $key = $this->parent->getAttribute($this->parentKey);
        $query = $this->baseQuery($query);

        return $key === null ? $query->whereIn($this->qualifiedForeignPivotKey(), []) : $query->where($this->qualifiedForeignPivotKey(), $key);
    }

    /**
     * Join the pivot to the related table and select the related columns plus
     * the parent-side pivot key (used to group eager results).
     *
     * @param null|ModelQuery<Model> $query
     *
     * @return ModelQuery<Model>
     */
    private function baseQuery(?ModelQuery $query = null): ModelQuery
    {
        $query ??= $this->query;
        $relatedTable = $query->getModel()->getTable();

        return $query
            ->join(
                $this->table,
                $this->table . '.' . $this->relatedPivotKey,
                '=',
                $relatedTable . '.' . $this->relatedKey,
            )
            ->select($relatedTable . '.*', $this->qualifiedForeignPivotKey());
    }

    private function qualifiedForeignPivotKey(): string
    {
        return $this->table . '.' . $this->foreignPivotKey;
    }
}
