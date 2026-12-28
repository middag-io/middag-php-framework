<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Persistence\Internal;

use Closure;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\Query\QueryBuilder;
use Middag\Framework\Persistence\Scope\Scope;

/**
 * The global scopes that a model was read under, each with the conditions that
 * it gave at that moment. The write of that model asks it whether the row may be
 * reached (FW-013).
 *
 * A row that was read under a scope that still gives the same conditions is
 * written by its id. When a scope now gives other ones, such as the ones of
 * another customer, the row is read under it first. Each scope answers alone: a
 * post that left the one of the published posts is still of its customer.
 *
 * @internal
 */
final class ReadFilter
{
    /**
     * @param array<string, array{Closure|Scope, QueryBuilder}> $scopes by identifier: the scope, and what it added to the query
     */
    public function __construct(private array $scopes) {}

    /**
     * A scope may hold a closure and its conditions hold the connection, so a
     * model that was serialized comes back with no filter to compare with.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->scopes = [];
    }

    /**
     * Whether a write by id may reach the row.
     *
     * @param bool $sameRow whether the id is the one that was read
     */
    public function reaches(Model $model, mixed $key, bool $sameRow): bool
    {
        $registered = $model::getGlobalScopes();

        foreach ($this->scopes as $identifier => [$scope, $then]) {
            $now = $this->conditionsOf($registered[$identifier] ?? $scope, $model);

            if ($sameRow && $now->compile() === $then->compile()) {
                continue;
            }

            if ($this->matches($now, $model, $key)) {
                continue;
            }

            // Hidden now, and hidden too by the conditions of the read: the row
            // left the scope by a change of its own, and the scope is the same.
            if (!$sameRow || $this->matches($then, $model, $key)) {
                return false;
            }
        }

        return true;
    }

    private function conditionsOf(Closure|Scope $scope, Model $model): QueryBuilder
    {
        $query = $model->newModelQuery();
        $bare = $query->toBuilder()->clone();

        return $query->withGlobalScope('scope', $scope)->toBuilder()->addedSince($bare);
    }

    private function matches(QueryBuilder $conditions, Model $model, mixed $key): bool
    {
        return $conditions->clone()->where($model->getTable() . '.' . $model->getKeyName(), $key)->exists();
    }
}
