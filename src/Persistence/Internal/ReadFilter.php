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
use Throwable;

/**
 * What a model knows about the global scopes that hold its row, for the write
 * by id to ask (FW-013). It keeps, for each scope, the conditions that it gave
 * when the row was read or created, as text and values: they come back with a
 * serialized model.
 *
 * While each scope still gives those conditions, a write by id asks only that the
 * row holds, in the columns that the scopes compare, the values that the model
 * knows: who moved the row to another customer meanwhile is then seen.
 * When one gives others, such as the ones of another customer, the row in the
 * database answers: it is written only if the conditions of now reach it. A
 * model that knows nothing of its row, such as one built by hand, asks the
 * database for every scope of its class.
 *
 * @internal
 */
final class ReadFilter
{
    /**
     * @param null|array<string, array{null|Closure|Scope, array<mixed>}> $scopes by identifier: the scope, and what it added
     *                                                                            to the query; null when nothing is known
     */
    private function __construct(private ?array $scopes) {}

    /**
     * A scope may hold a closure, which cannot be serialized; what it added can.
     *
     * @return array{scopes: null|array<string, array<mixed>>}
     */
    public function __serialize(): array
    {
        return ['scopes' => null === $this->scopes ? null : array_map(static fn (array $scope): array => $scope[1], $this->scopes)];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $scopes = $data['scopes'] ?? null;
        $this->scopes = is_array($scopes) ? array_map(static fn (array $then): array => [null, $then], $scopes) : null;
    }

    /**
     * @param array<string, array{Closure|Scope, QueryBuilder}> $added what each scope added to the query of the read
     */
    public static function read(array $added): self
    {
        return new self(array_map(static fn (array $scope): array => [$scope[0], $scope[1]->compile()], $added));
    }

    public static function unknown(): self
    {
        return new self(null);
    }

    /**
     * The scopes of the class as they are now, for a row that this instance
     * wrote. A scope that cannot say leaves the model knowing nothing.
     */
    public static function created(Model $model): self
    {
        $filter = new self(null);

        try {
            $scopes = [];

            foreach ($model::getGlobalScopes() as $identifier => $scope) {
                $scopes[$identifier] = [$scope, $filter->conditionsOf($scope, $model)->compile()];
            }
        } catch (Throwable) {
            return $filter;
        }

        $filter->scopes = $scopes;

        return $filter;
    }

    /**
     * Whether a write by id may reach the row.
     *
     * @param bool                 $sameRow whether the id is the one that was read
     * @param array<string, mixed> $known   the values of the row as the model last read or wrote them
     *
     * @return null|array<string, mixed> null when the row is not for this write; else the values that
     *                                   the row has to hold still, which the write carries with the id
     */
    public function reaches(Model $model, mixed $key, bool $sameRow, array $known): ?array
    {
        $registered = $model::getGlobalScopes();

        if (null === $this->scopes) {
            foreach ($registered as $scope) {
                if (!$this->matches($this->conditionsOf($scope, $model), $model, $key)) {
                    return null;
                }
            }

            return [];
        }

        $held = [];

        foreach ($this->scopes as $identifier => [$scope, $then]) {
            $scope = $registered[$identifier] ?? $scope;

            // A scope of one query only, which a serialized model no longer has.
            if (null === $scope) {
                continue;
            }

            $now = $this->conditionsOf($scope, $model);

            if ($sameRow && $now->compile() === $then) {
                $held = [...$held, ...$now->columnsHeldByValue()];

                continue;
            }

            if (!$this->matches($now, $model, $key)) {
                return null;
            }
        }

        return $this->stillHolds($model, $key, array_values(array_unique($held)), $known);
    }

    /**
     * Whether the row of that id is there and no longer holds those values.
     *
     * `$locked` reads the row as it is now. A plain read inside a transaction of
     * MySQL or MariaDB still gives the row of before another one changed it,
     * while the write that counted no row saw the change.
     *
     * @param array<string, mixed> $held
     */
    public static function takenAway(Model $model, mixed $key, array $held, bool $locked = false): bool
    {
        $row = $model->newModelQuery()->toBuilder()->clone()->where($model->getKeyName(), $key);

        if ($locked) {
            $row = $row->lockForUpdate();
        }

        $asKnown = $row->clone();

        foreach ($held as $column => $value) {
            $asKnown->where($column, $value);
        }

        return !$asKnown->exists() && $row->exists();
    }

    /**
     * The values of those columns as the model knows them, when the row still
     * holds them. A column of another table, or one that the model never read,
     * says nothing; a row that is gone is left to the write itself.
     *
     * @param list<string>         $columns
     * @param array<string, mixed> $known
     *
     * @return null|array<string, mixed> null when the row is there and holds other values
     */
    private function stillHolds(Model $model, mixed $key, array $columns, array $known): ?array
    {
        $prefix = $model->getTable() . '.';
        $held = [];

        foreach ($columns as $column) {
            $name = str_starts_with($column, $prefix) ? substr($column, strlen($prefix)) : $column;

            if (array_key_exists($name, $known)) {
                $held[$name] = $known[$name];
            }
        }

        return [] === $held || !self::takenAway($model, $key, $held) ? $held : null;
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
