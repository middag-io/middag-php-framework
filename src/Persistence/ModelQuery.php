<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Persistence;

use BadMethodCallException;
use Closure;
use LogicException;
use Middag\Framework\Persistence\Internal\ReadFilter;
use Middag\Framework\Persistence\Query\Expression;
use Middag\Framework\Persistence\Query\Page;
use Middag\Framework\Persistence\Query\QueryBuilder;
use Middag\Framework\Persistence\Relation\Relation;
use Middag\Framework\Persistence\Scope\Scope;

/**
 * Model-aware query wrapper (the Eloquent\Builder analog).
 *
 * Wraps a mutable {@see QueryBuilder} and a prototype model: fluent methods
 * change the underlying builder and return $this, while the terminals hydrate
 * raw rows into model instances. This is what makes Widget::where(...)->get()
 * return Widget[] instead of plain arrays.
 *
 * @template TModel of Model
 *
 * @api
 */
final class ModelQuery
{
    /** @var list<string> */
    private array $eagerLoad = [];

    /**
     * The global scopes this query carries, by identifier. Model::newQuery()
     * registers them; withoutGlobalScope() removes them.
     *
     * @var array<string, Closure|Scope>
     */
    private array $scopes = [];

    /**
     * @param TModel $model
     */
    public function __construct(
        private QueryBuilder $query,
        private readonly Model $model,
    ) {}

    /**
     * Dispatch a local scope: $query->active() invokes Model::scopeActive($query).
     * The scope runs on this query and the call returns $this, so calls keep
     * chaining. The conditions it adds are grouped, and the earlier ones too
     * when they contain an `or`, so a local `orWhere()` cannot escape into the
     * caller's conditions (`Eloquent\Builder::callNamedScope()` goes through
     * `callScope()`).
     *
     * @param array<int, mixed> $parameters
     */
    public function __call(string $method, array $parameters): static
    {
        $scope = 'scope' . ucfirst($method);

        if (method_exists($this->model, $scope)) {
            $this->callScope(function () use ($scope, $parameters): void {
                $this->model->{$scope}($this, ...$parameters); // @phpstan-ignore-line — dynamic local-scope dispatch on the model
            });

            return $this;
        }

        throw new BadMethodCallException(sprintf(
            'Call to undefined method %s::%s() (no local scope "%s").',
            $this->model::class,
            $method,
            $scope,
        ));
    }

    /**
     * A cloned ModelQuery is independent: it gets a clone of the builder.
     */
    public function __clone()
    {
        $this->query = $this->query->clone();
    }

    // ========================================================================
    // FLUENT PASSTHROUGH (the builder is mutable; returns $this)
    // ========================================================================

    public function where(Closure|Expression|string $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        $this->query = match (func_num_args()) {
            1 => $this->query->where($column),
            2 => $this->query->where($column, $operator),
            3 => $this->query->where($column, $operator, $value),
            default => $this->query->where($column, $operator, $value, $boolean),
        };

        return $this;
    }

    public function orWhere(Closure|Expression|string $column, mixed $operator = null, mixed $value = null): static
    {
        $this->query = match (func_num_args()) {
            1 => $this->query->orWhere($column),
            2 => $this->query->orWhere($column, $operator),
            default => $this->query->orWhere($column, $operator, $value),
        };

        return $this;
    }

    /**
     * @param array<int, mixed> $values
     */
    public function whereIn(string $column, array $values): static
    {
        $this->query = $this->query->whereIn($column, $values);

        return $this;
    }

    /**
     * @param array<int, mixed> $values
     */
    public function whereNotIn(string $column, array $values): static
    {
        $this->query = $this->query->whereNotIn($column, $values);

        return $this;
    }

    public function whereBetween(string $column, mixed $min, mixed $max): static
    {
        $this->query = $this->query->whereBetween($column, $min, $max);

        return $this;
    }

    public function whereNull(string $column): static
    {
        $this->query = $this->query->whereNull($column);

        return $this;
    }

    public function whereNotNull(string $column): static
    {
        $this->query = $this->query->whereNotNull($column);

        return $this;
    }

    public function orderBy(Expression|string $column, string $direction = 'asc'): static
    {
        $this->query = $this->query->orderBy($column, $direction);

        return $this;
    }

    public function latest(string $column = 'id'): static
    {
        $this->query = $this->query->latest($column);

        return $this;
    }

    public function oldest(string $column = 'id'): static
    {
        $this->query = $this->query->oldest($column);

        return $this;
    }

    public function limit(int $limit): static
    {
        $this->query = $this->query->limit($limit);

        return $this;
    }

    public function offset(int $offset): static
    {
        $this->query = $this->query->offset($offset);

        return $this;
    }

    public function forPage(int $page, int $perPage): static
    {
        $this->query = $this->query->forPage($page, $perPage);

        return $this;
    }

    public function select(Expression|string ...$columns): static
    {
        $this->query = $this->query->select(...$columns);

        return $this;
    }

    public function join(string $table, string $first, string $operator, string $second): static
    {
        $this->query = $this->query->join($table, $first, $operator, $second);

        return $this;
    }

    public function leftJoin(string $table, string $first, string $operator, string $second): static
    {
        $this->query = $this->query->leftJoin($table, $first, $operator, $second);

        return $this;
    }

    public function whereColumn(string $first, ?string $operator = null, ?string $second = null): static
    {
        $this->query = match (func_num_args()) {
            2 => $this->query->whereColumn($first, $operator),
            default => $this->query->whereColumn($first, $operator, $second),
        };

        return $this;
    }

    public function orWhereColumn(string $first, ?string $operator = null, ?string $second = null): static
    {
        $this->query = match (func_num_args()) {
            2 => $this->query->orWhereColumn($first, $operator),
            default => $this->query->orWhereColumn($first, $operator, $second),
        };

        return $this;
    }

    public function groupBy(Expression|string ...$columns): static
    {
        $this->query = $this->query->groupBy(...$columns);

        return $this;
    }

    public function having(Expression|string $column, mixed $operator = null, mixed $value = null): static
    {
        $this->query = match (func_num_args()) {
            2 => $this->query->having($column, $operator),
            default => $this->query->having($column, $operator, $value),
        };

        return $this;
    }

    public function orHaving(Expression|string $column, mixed $operator = null, mixed $value = null): static
    {
        $this->query = match (func_num_args()) {
            2 => $this->query->orHaving($column, $operator),
            default => $this->query->orHaving($column, $operator, $value),
        };

        return $this;
    }

    public function orderByDesc(Expression|string $column): static
    {
        $this->query = $this->query->orderByDesc($column);

        return $this;
    }

    // ========================================================================
    // GLOBAL SCOPES
    // ========================================================================

    /**
     * Register a global scope on this query (identifier and scope), as
     * `Eloquent\Builder::withGlobalScope()`.
     */
    public function withGlobalScope(string $identifier, Closure|Scope $scope): static
    {
        $this->scopes[$identifier] = $scope;

        return $this;
    }

    /**
     * Remove one global scope, by its class or its identifier, as
     * `Eloquent\Builder::withoutGlobalScope()`.
     */
    public function withoutGlobalScope(Scope|string $scope): static
    {
        unset($this->scopes[is_string($scope) ? $scope : $scope::class]);

        return $this;
    }

    /**
     * Remove the given global scopes, or all of them with null, as
     * `Eloquent\Builder::withoutGlobalScopes()`. Nothing else turns a scope off.
     *
     * @param null|array<int, Scope|string> $scopes
     */
    public function withoutGlobalScopes(?array $scopes = null): static
    {
        if ($scopes === null) {
            $this->scopes = [];

            return $this;
        }

        foreach ($scopes as $scope) {
            $this->withoutGlobalScope($scope);
        }

        return $this;
    }

    // ========================================================================
    // HYDRATING TERMINALS (every terminal applies the global scopes first)
    // ========================================================================

    /**
     * @return Collection<int, TModel> built by the model's newCollection() hook
     */
    public function get(): Collection
    {
        $models = $this->hydrate($this->scoped($filter)->get(), $filter);

        if ($models !== [] && $this->eagerLoad !== []) {
            // eagerLoadRelations() sets the relations on the models it was
            // given and hands the same ones back, so the model type holds.
            /** @var array<int, TModel> $models */
            $models = $this->eagerLoadRelations($models);
        }

        return $this->model->newCollection($models);
    }

    /**
     * @return null|TModel
     */
    public function first(): ?Model
    {
        $row = $this->scoped($filter)->first();

        if ($row === null) {
            return null;
        }

        [$model] = $this->hydrate([$row], $filter);

        if ($this->eagerLoad !== []) {
            $this->eagerLoadRelations([$model]);
        }

        return $model;
    }

    /**
     * @return null|TModel
     */
    public function find(mixed $id): ?Model
    {
        $row = $this->scoped($filter)->find($id, $this->model->getKeyName());

        if ($row === null) {
            return null;
        }

        [$model] = $this->hydrate([$row], $filter);

        // Eloquent\Builder::find() goes through first(), so with() and the
        // model's $with apply.
        if ($this->eagerLoad !== []) {
            $this->eagerLoadRelations([$model]);
        }

        return $model;
    }

    /**
     * @return Page<TModel>
     */
    public function paginate(int $page, int $perPage): Page
    {
        $result = $this->scoped($filter)->paginate($page, $perPage);

        return new Page($this->hydrateWithRelations($result->items(), $filter), $result->total(), $result->page(), $result->perpage());
    }

    public function count(): int
    {
        return $this->scoped()->count();
    }

    public function sum(string $column): float|int|string
    {
        return $this->scoped()->sum($column);
    }

    public function avg(string $column): float|int|string|null
    {
        return $this->scoped()->avg($column);
    }

    public function min(string $column): mixed
    {
        return $this->scoped()->min($column);
    }

    public function max(string $column): mixed
    {
        return $this->scoped()->max($column);
    }

    /**
     * @return iterable<int, TModel>
     */
    public function cursor(): iterable
    {
        foreach ($this->scoped($filter)->cursor() as $row) {
            foreach ($this->hydrate([$row], $filter) as $model) {
                yield $model;
            }
        }
    }

    /**
     * Rows are read in pages of $chunkSize ordered by the key when the query has
     * no order, and with() relations are loaded once per page.
     *
     * @return iterable<int, TModel>
     */
    public function lazy(int $chunkSize = 1000): iterable
    {
        $chunkSize = max(1, $chunkSize);

        if ($this->eagerLoad === []) {
            foreach ($this->ordered($filter)->lazy($chunkSize) as $row) {
                foreach ($this->hydrate([$row], $filter) as $model) {
                    yield $model;
                }
            }

            return;
        }

        $batch = [];
        foreach ($this->ordered($filter)->lazy($chunkSize) as $row) {
            $batch[] = $row;

            if (count($batch) === $chunkSize) {
                yield from $this->hydrateWithRelations($batch, $filter);
                $batch = [];
            }
        }

        if ($batch !== []) {
            yield from $this->hydrateWithRelations($batch, $filter);
        }
    }

    /**
     * Rows are read in pages ordered by the key when the query has no order, and
     * with() relations are loaded once per page.
     *
     * @param callable(Collection<int, TModel>): mixed $callback
     */
    public function chunk(int $size, callable $callback): bool
    {
        $query = $this->ordered($filter);

        return $query->chunk($size, fn (array $rows) => $callback($this->model->newCollection($this->hydrateWithRelations($rows, $filter))));
    }

    public function exists(): bool
    {
        return $this->scoped()->exists();
    }

    public function value(string $column): mixed
    {
        return $this->scoped()->value($column);
    }

    /**
     * @return array<int|string, mixed>
     */
    public function pluck(string $column, ?string $key = null): array
    {
        return $this->scoped()->pluck($column, $key);
    }

    /**
     * Mass update. It fires no model event, because no model is loaded; global
     * scopes apply (FW-013). Refused when the caller wrote no condition; the one
     * a global scope adds does not count. Every row is {@see self::updateAll()}.
     *
     * @param array<string, mixed> $values
     *
     * @throws LogicException when the caller wrote no condition
     */
    public function update(array $values): int
    {
        return $this->scoped()->update($values);
    }

    /**
     * Mass update of every row the query reaches, also with no condition. The
     * global scopes still apply, and no model event fires.
     *
     * @param array<string, mixed> $values
     */
    public function updateAll(array $values): int
    {
        return $this->scoped()->updateAll($values);
    }

    /**
     * Mass delete. It fires no model event, because no model is loaded; global
     * scopes apply (FW-013). Refused when the caller wrote no condition; the one
     * a global scope adds does not count. Every row is {@see self::deleteAll()}.
     *
     * @throws LogicException when the caller wrote no condition
     */
    public function delete(): int
    {
        return $this->scoped()->delete();
    }

    /**
     * Mass delete of every row the query reaches, also with no condition. The
     * global scopes still apply, and no model event fires.
     */
    public function deleteAll(): int
    {
        return $this->scoped()->deleteAll();
    }

    public function toSql(): string
    {
        return $this->scoped()->toSql();
    }

    /**
     * The builder with the global scopes applied (a clone when any applies), as
     * `Eloquent\Builder::toBase()`.
     */
    public function toBuilder(): QueryBuilder
    {
        return $this->scoped();
    }

    /**
     * @return TModel
     */
    public function getModel(): Model
    {
        return $this->model;
    }

    /**
     * Queue relations to eager-load with the result set (avoids N+1 reads).
     */
    public function with(string ...$relations): static
    {
        $this->eagerLoad = array_values(array_merge($this->eagerLoad, $relations));

        return $this;
    }

    /**
     * Load every queued relation onto the given models — one query per relation.
     *
     * @param array<int, Model> $models
     *
     * @return array<int, Model>
     */
    public function eagerLoadRelations(array $models): array
    {
        foreach ($this->eagerLoad as $name) {
            $relation = $this->model->{$name}(); // @phpstan-ignore-line — relationship method on the model

            if ($relation instanceof Relation) {
                $relation->addEagerConstraints($models);
                $models = $relation->match($models, $relation->getEager(), $name);
            }
        }

        return $models;
    }

    /**
     * The scoped builder, ordered by the table-qualified model key when it has
     * no order: paging over an unordered query can repeat or skip rows, and a
     * joined table with the same column name would make a bare key ambiguous
     * (`Eloquent\Builder::enforceOrderBy()` uses `getQualifiedKeyName()`).
     *
     * @param-out ReadFilter $filter
     */
    private function ordered(?ReadFilter &$filter = null): QueryBuilder
    {
        $builder = $this->scoped($filter);

        return $builder->hasOrders() ? $builder : $builder->orderBy($this->model->getTable() . '.' . $this->model->getKeyName());
    }

    /**
     * Hydrate rows and, when with() relations are set, load them on the batch.
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return list<TModel>
     */
    private function hydrateWithRelations(array $rows, ?ReadFilter $filter): array
    {
        $models = $this->hydrate($rows, $filter);

        if ($models !== [] && $this->eagerLoad !== []) {
            // Same models, with their relations set: see get().
            /** @var array<int, TModel> $models */
            $models = $this->eagerLoadRelations($models);
        }

        return array_values($models);
    }

    /**
     * The builder a terminal runs: the query's own when it carries no global
     * scope, else a clone with every scope applied, so a ModelQuery can be
     * inspected and reused (`Eloquent\Builder::applyScopes()`).
     *
     * @param null|ReadFilter $filter receives the scopes with what each one added
     *
     * @param-out ReadFilter $filter
     */
    private function scoped(?ReadFilter &$filter = null): QueryBuilder
    {
        // With no scope there is nothing to hold the row, and that is known.
        $filter = ReadFilter::read([]);

        if ($this->scopes === []) {
            return $this->query;
        }

        $copy = clone $this;
        $copy->scopes = [];
        $callerWroteNone = $copy->query->countWheres() === 0;
        // Group an `or` of the caller first, so what follows is of the scopes alone.
        $copy->query->nestWheresFrom($copy->query->countWheres());
        $added = [];

        foreach ($this->scopes as $identifier => $scope) {
            $before = $copy->query->clone();
            $copy->callScope(function () use ($copy, $scope): void {
                if ($scope instanceof Scope) {
                    $scope->apply($copy, $this->model);

                    return;
                }

                $scope($copy, $this->model);
            });
            $added[$identifier] = [$scope, $copy->query->addedSince($before)];
        }

        if ($callerWroteNone) {
            $copy->query->markWheresAsScope();
        }

        $filter = ReadFilter::read($added);

        return $copy->query;
    }

    /**
     * Run a scope and group the conditions it added (`Eloquent\Builder::callScope()`).
     */
    private function callScope(Closure $scope): void
    {
        $original = $this->query->countWheres();

        $scope();

        if ($this->query->countWheres() > $original) {
            $this->query->nestWheresFrom($original);
        }
    }

    /**
     * Hydrate rows into models and fire `retrieved`. The dispatcher is asked
     * once per call whether anyone listens, so a model with no listener costs
     * a lookup per query and nothing per row.
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, TModel>
     */
    private function hydrate(array $rows, ?ReadFilter $filter): array
    {
        $models = array_map(fn (array $row): Model => $this->model->newFromBuilder($row), $rows);

        if ($filter instanceof ReadFilter) {
            foreach ($models as $model) {
                $model->readUnder($filter);
            }
        }

        if ($models !== [] && $this->model->isListeningForRetrieved()) {
            foreach ($models as $model) {
                $model->fireRetrieved();
            }
        }

        return $models;
    }
}
