<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Persistence\Query;

use Closure;
use Generator;
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\SqlDialectInterface;
use Middag\Framework\Database\Enum\Capability;
use Middag\Framework\Database\SqlIdentifier;
use Middag\Framework\Database\StandardSqlDialect;
use Middag\Framework\Persistence\Contract\QueryBuilderInterface;
use Middag\Framework\Shared\Enum\Operator;

/**
 * Eloquent-like fluent query builder with OFF/ON modes.
 *
 * ON mode (built WITH a connection via on() or a Model) executes terminals
 * (get/first/count/paginate/insert/update/delete) directly against the
 * {@see ConnectionAdapterInterface}. OFF mode (built WITHOUT a connection via for())
 * only constructs the query AST: compile()/toSql() return inspectable SQL +
 * positional bindings for caching, testing, or feeding another ORM, while the
 * execution terminals throw. "Eloquent to help, not hinder."
 *
 * Mutable, as Illuminate\Database\Query\Builder is: every fluent method changes
 * the receiver and returns $this, so `$q->where('a', 1); $q->where('b', 2);`
 * accumulates. Branching a shared base needs {@see self::clone()}. The
 * terminals (get, first, find, value, pluck, count, exists, paginate, chunk,
 * lazy, cursor and the aggregates) never change the caller's builder; they
 * work on a clone where they need to add a limit or an offset. The for() /
 * compile() / toSql() mode is the framework's own extension. The read path compiles ANSI
 * SQL with positional `?` placeholders; the per-row write helpers on the
 * {@see ConnectionAdapterInterface} own their own placeholder style.
 *
 * Values are always bound. Identifiers cannot be bound, so every identifier
 * a method takes (table, column, select item, alias, join target and operator,
 * GROUP BY / ORDER BY / HAVING target, write column) is checked against an
 * allowlist when the method is called and an {@see InvalidArgumentException}
 * is thrown before any SQL is built: names are `[A-Za-z_][A-Za-z0-9_]*`, joined
 * by dots (`table.column`); select items may also be `*` or `table.*`, and a
 * selected column may carry `[AS] alias`. Identifiers are validated, not
 * quoted. A plain string is always checked; aggregates and other functions
 * (`COUNT(*)`, `SUM(amount)`) are not identifiers and go through an
 * {@see Expression}, which select()/addSelect(), orderBy(), groupBy(), the
 * left side of having() and the left side of where() accept and write
 * verbatim. The aggregate terminals (count(), sum(), avg(), min(), max())
 * build their own SQL and take a plain column. A reserved word used as a
 * name also needs an Expression with the engine's quoting.
 *
 * The check is a guard against programming errors, not input validation: a
 * column that comes from a request (a sort or filter parameter) must be
 * checked by the application against its own allowlist first, otherwise a
 * bad value surfaces as an InvalidArgumentException (a 500 through the HTTP
 * kernel).
 *
 * @api
 */
final class QueryBuilder implements QueryBuilderInterface
{
    private const array COMPARISON_OPERATORS = [
        Operator::Eq->value => true,
        Operator::Neq->value => true,
        Operator::Gt->value => true,
        Operator::Gte->value => true,
        Operator::Lt->value => true,
        Operator::Lte->value => true,
        Operator::Like->value => true,
    ];

    /** @var array<int, Expression|string> */
    private array $columns = ['*'];

    private bool $distinct = false;

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $wheres = [];

    /** True while every WHERE comes from a global scope: the caller wrote none. */
    private bool $onlyScopeWheres = false;

    /**
     * @var array<int, array{type: string, table: string, first: string, operator: string, second: string, alias?: string}>
     */
    private array $joins = [];

    /**
     * @var array<int, array{column: Expression|string, direction: string}>
     */
    private array $orders = [];

    private ?int $limit = null;

    private ?int $offset = null;

    /** Row-lock mode: 'update' (FOR UPDATE), 'share' (FOR SHARE), or null (no lock). */
    private ?string $lockMode = null;

    /** @var array<int, Expression|string> */
    private array $groups = [];

    /**
     * @var array<int, array{boolean: string, column: Expression|string, operator: string, value: mixed}>
     */
    private array $havings = [];

    /**
     * @var array<int, array{query: QueryBuilder, all: bool}>
     */
    private array $unions = [];

    public function __construct(
        private string $table,
        private ?ConnectionAdapterInterface $connection = null,
    ) {
        $this->table = SqlIdentifier::table($table);
    }

    /**
     * Nested group builders (and union arguments) are objects: copy them too,
     * so a clone shares no mutable state with the original.
     */
    public function __clone()
    {
        foreach ($this->wheres as $i => $where) {
            if (($where['type'] ?? null) === 'nested' && $where['query'] instanceof self) {
                $this->wheres[$i]['query'] = $where['query']->clone();
            }
        }

        foreach ($this->unions as $i => $union) {
            $this->unions[$i]['query'] = $union['query']->clone();
        }
    }

    /**
     * Build an OFF-mode (connection-less) builder for SQL inspection.
     */
    public static function for(string $table): static
    {
        return new self($table);
    }

    /**
     * Build an ON-mode builder bound to a connection; terminals execute.
     */
    public static function on(ConnectionAdapterInterface $connection, string $table): static
    {
        return new self($table, $connection);
    }

    // ========================================================================
    // WHERE
    // ========================================================================

    /**
     * Add a WHERE condition.
     *
     * Forms: where(Closure) for a nested AND group; where(col, value) for an
     * equality shortcut; where(col, Operator|opString, value) for an explicit
     * comparison. A group Closure receives a new builder on the same table and
     * connection, as Laravel's does; its return value is ignored and a group
     * that added no condition adds nothing, e.g.
     * where(function (QueryBuilder $q) { $q->where('a', 1)->orWhere('b', 2); }).
     * An {@see Expression} column is written verbatim; the value stays bound.
     */
    public function where(Closure|Expression|string $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        if ($column instanceof Closure) {
            return $this->whereNested($column, $boolean);
        }

        if (func_num_args() < 3) {
            if (func_num_args() < 2) {
                throw new InvalidArgumentException('where() requires a value or a comparison operator and value.');
            }
            $value = $operator;
            $resolved = Operator::Eq;
        } else {
            $resolved = $this->resolveComparisonOperator($operator);
        }

        // Illuminate\Database\Query\Builder::where(): a null value with `=` or
        // `<>` is not a comparison (`col = NULL` never matches), it is IS [NOT] NULL.
        if ($value === null) {
            if ($resolved === Operator::Eq || $resolved === Operator::Neq) {
                return $this->whereNull($column, $boolean, $resolved === Operator::Neq);
            }

            // `col > NULL` and `col LIKE NULL` never match: refuse them, as
            // Illuminate\Database\Query\Builder::invalidOperatorAndValue().
            throw new InvalidArgumentException('Illegal operator and value combination: a null value only works with = or <>.');
        }

        return $this->pushWhere([
            'type' => 'basic',
            'boolean' => $this->normalizeBoolean($boolean),
            'column' => $this->columnOrExpression($column),
            'operator' => $resolved,
            'value' => $value,
        ]);
    }

    public function orWhere(Closure|Expression|string $column, mixed $operator = null, mixed $value = null): static
    {
        if ($column instanceof Closure) {
            return $this->whereNested($column, 'or');
        }

        if (func_num_args() < 2) {
            throw new InvalidArgumentException('orWhere() requires a value or a comparison operator and value.');
        }

        if (func_num_args() < 3) {
            // 2-arg shortcut: orWhere(col, value) -> equality. Pass an explicit
            // operator so where() sees a 4-arg call and treats $operator as the value.
            return $this->where($column, Operator::Eq, $operator, 'or');
        }

        return $this->where($column, $operator, $value, 'or');
    }

    /**
     * @param array<int, mixed> $values
     */
    public function whereIn(string $column, array $values, string $boolean = 'and', bool $not = false): static
    {
        return $this->pushWhere([
            'type' => 'in',
            'boolean' => $this->normalizeBoolean($boolean),
            'column' => SqlIdentifier::column($column),
            'values' => array_values($values),
            'not' => $not,
        ]);
    }

    /**
     * @param array<int, mixed> $values
     */
    public function whereNotIn(string $column, array $values, string $boolean = 'and'): static
    {
        return $this->whereIn($column, $values, $boolean, true);
    }

    /**
     * @param array<int, mixed> $values
     */
    public function orWhereIn(string $column, array $values): static
    {
        return $this->whereIn($column, $values, 'or');
    }

    public function whereBetween(string $column, mixed $min, mixed $max, string $boolean = 'and', bool $not = false): static
    {
        return $this->pushWhere([
            'type' => 'between',
            'boolean' => $this->normalizeBoolean($boolean),
            'column' => SqlIdentifier::column($column),
            'min' => $min,
            'max' => $max,
            'not' => $not,
        ]);
    }

    public function whereNull(Expression|string $column, string $boolean = 'and', bool $not = false): static
    {
        return $this->pushWhere([
            'type' => 'null',
            'boolean' => $this->normalizeBoolean($boolean),
            'column' => $this->columnOrExpression($column),
            'not' => $not,
        ]);
    }

    public function whereNotNull(Expression|string $column, string $boolean = 'and'): static
    {
        return $this->whereNull($column, $boolean, true);
    }

    /**
     * Add a WHERE that compares two columns (no bound value), e.g.
     * whereColumn('updated_at', '>', 'created_at'). The 2-arg form
     * whereColumn('a', 'b') is an equality shortcut.
     */
    public function whereColumn(string $first, ?string $operator = null, ?string $second = null, string $boolean = 'and'): static
    {
        if (func_num_args() < 3) {
            if ($operator === null) {
                throw new InvalidArgumentException('whereColumn() requires a second column.');
            }
            $second = $operator;
            $sqlOperator = Operator::Eq->value;
        } else {
            $sqlOperator = $this->resolveComparisonOperator($operator)->value;
        }

        if ($second === null) {
            throw new InvalidArgumentException('whereColumn() requires a second column.');
        }

        return $this->pushWhere([
            'type' => 'column',
            'boolean' => $this->normalizeBoolean($boolean),
            'first' => SqlIdentifier::column($first),
            'operator' => $sqlOperator,
            'second' => SqlIdentifier::column($second),
        ]);
    }

    public function orWhereColumn(string $first, ?string $operator = null, ?string $second = null): static
    {
        if (func_num_args() < 3) {
            // 2-arg shortcut: orWhereColumn(first, second) -> equality. Pass an
            // explicit operator so whereColumn() sees a 4-arg call.
            return $this->whereColumn($first, '=', $operator, 'or');
        }

        return $this->whereColumn($first, $operator, $second, 'or');
    }

    // ========================================================================
    // SELECT / DISTINCT / JOIN / ORDER / LIMIT
    // ========================================================================

    /**
     * Set the select list. A plain string is `*`, `table.*` or a column with
     * an optional `[AS] alias`; an {@see Expression} is written verbatim.
     */
    public function select(Expression|string ...$columns): static
    {
        $columns = array_map($this->selectItem(...), $columns);

        return $this->copy(function (self $q) use ($columns): void {
            $q->columns = $columns === [] ? ['*'] : array_values($columns);
        });
    }

    public function addSelect(Expression|string ...$columns): static
    {
        $columns = array_map($this->selectItem(...), $columns);

        return $this->copy(function (self $q) use ($columns): void {
            $base = $q->columns === ['*'] ? [] : $q->columns;
            $q->columns = array_values(array_merge($base, $columns));
        });
    }

    public function distinct(bool $value = true): static
    {
        return $this->copy(function (self $q) use ($value): void {
            $q->distinct = $value;
        });
    }

    public function join(string $table, string $first, string $operator, string $second): static
    {
        return $this->addJoin('inner', $table, $first, $operator, $second);
    }

    public function joinRef(RelationRef $ref, ?string $alias = null): static
    {
        // A join without them would answer rows that the relation leaves out.
        if ($ref->additionalPredicates !== []) {
            throw new InvalidArgumentException(sprintf('The relation with "%s" has predicates of its own, which joinRef() cannot apply.', $ref->targetTable));
        }

        $targetAlias = $ref->alias($alias);
        $type = strtolower($ref->normalizedJoinType());

        return $this->addJoin(
            $type,
            $ref->targetTable,
            $targetAlias . '.' . $ref->targetField,
            '=',
            $this->table . '.' . $ref->localField,
            $targetAlias === $ref->targetTable ? null : $targetAlias,
        );
    }

    public function leftJoin(string $table, string $first, string $operator, string $second): static
    {
        return $this->addJoin('left', $table, $first, $operator, $second);
    }

    /**
     * Whether the query has an order of its own (a union part's order does not
     * count): paging terminals use it to add a stable key order.
     *
     * @internal
     */
    public function hasOrders(): bool
    {
        return $this->orders !== [];
    }

    /**
     * Whether the order of the query has this column. A name with no table is
     * a column of the table of the query, so `id` and `orders.id` are the same
     * one here. An Expression is not read.
     *
     * @internal
     */
    public function hasOrderOn(string $column): bool
    {
        $qualified = fn (string $name): string => str_contains($name, '.') ? $name : $this->table . '.' . $name;

        foreach ($this->orders as $order) {
            if (is_string($order['column']) && $qualified($order['column']) === $qualified($column)) {
                return true;
            }
        }

        return false;
    }

    public function orderBy(Expression|string $column, string $direction = 'asc'): static
    {
        $column = $this->columnOrExpression($column);
        $normalized = SqlIdentifier::direction($direction);

        return $this->copy(function (self $q) use ($column, $normalized): void {
            $q->orders[] = ['column' => $column, 'direction' => $normalized];
        });
    }

    public function orderByDesc(Expression|string $column): static
    {
        return $this->orderBy($column, 'desc');
    }

    public function latest(string $column = 'id'): static
    {
        return $this->orderBy($column, 'desc');
    }

    public function oldest(string $column = 'id'): static
    {
        return $this->orderBy($column, 'asc');
    }

    public function limit(int $limit): static
    {
        return $this->copy(function (self $q) use ($limit): void {
            $q->limit = max(0, $limit);
        });
    }

    public function offset(int $offset): static
    {
        return $this->copy(function (self $q) use ($offset): void {
            $q->offset = max(0, $offset);
        });
    }

    public function forPage(int $page, int $perPage): static
    {
        $page = max(1, $page);
        $perPage = max(1, $perPage);

        return $this->limit($perPage)->offset(($page - 1) * $perPage);
    }

    /**
     * Acquire an exclusive row lock (SELECT ... FOR UPDATE) on the matched rows.
     *
     * Only meaningful inside a transaction(): the lock is held until the
     * surrounding transaction commits or rolls back. An engine without row
     * locks, such as SQLite, runs the query without it: there the first write of
     * a transaction locks the whole database, and a read locks nothing. Ask
     * supports(Capability::RowLock) before relying on it.
     */
    public function lockForUpdate(): static
    {
        return $this->copy(function (self $q): void {
            $q->lockMode = 'update';
        });
    }

    /**
     * Acquire a shared row lock (SELECT ... FOR SHARE): concurrent reads stay
     * allowed, writes block until the transaction ends. Same transaction and
     * capability caveats as lockForUpdate().
     */
    public function sharedLock(): static
    {
        return $this->copy(function (self $q): void {
            $q->lockMode = 'share';
        });
    }

    // ========================================================================
    // GROUP BY / HAVING / UNION
    // ========================================================================

    public function groupBy(Expression|string ...$columns): static
    {
        $columns = array_map($this->columnOrExpression(...), $columns);

        return $this->copy(function (self $q) use ($columns): void {
            $q->groups = array_values(array_merge($q->groups, $columns));
        });
    }

    /**
     * Add a HAVING condition (filters grouped rows). having(col, value) is an
     * equality shortcut; having(col, op, value) is an explicit comparison.
     * Pass an aggregate as an {@see Expression}, e.g.
     * having(new Expression('COUNT(*)'), '>', 1); the value stays bound.
     */
    public function having(Expression|string $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        $column = $this->columnOrExpression($column);

        if (func_num_args() < 3) {
            if (func_num_args() < 2) {
                throw new InvalidArgumentException('having() requires a value or a comparison operator and value.');
            }
            $value = $operator;
            $sqlOperator = Operator::Eq->value;
        } else {
            $sqlOperator = $this->resolveComparisonOperator($operator)->value;
        }

        $normalizedBoolean = $this->normalizeBoolean($boolean);

        return $this->copy(function (self $q) use ($column, $sqlOperator, $value, $normalizedBoolean): void {
            $q->havings[] = [
                'boolean' => $normalizedBoolean,
                'column' => $column,
                'operator' => $sqlOperator,
                'value' => $value,
            ];
        });
    }

    public function orHaving(Expression|string $column, mixed $operator = null, mixed $value = null): static
    {
        if (func_num_args() < 2) {
            throw new InvalidArgumentException('orHaving() requires a value or a comparison operator and value.');
        }

        if (func_num_args() < 3) {
            return $this->having($column, Operator::Eq, $operator, 'or');
        }

        return $this->having($column, $operator, $value, 'or');
    }

    /**
     * Append a UNION with another builder. Only the other builder's compiled
     * SQL + bindings are used; the combined statement executes on this
     * builder's connection. unionAll() keeps duplicate rows.
     */
    public function union(self $query, bool $all = false): static
    {
        return $this->copy(function (self $q) use ($query, $all): void {
            // A clone, so the argument can change afterwards without reaching
            // this builder (Laravel keeps a reference).
            $q->unions[] = ['query' => $query->clone(), 'all' => $all];
        });
    }

    public function unionAll(self $query): static
    {
        return $this->union($query, true);
    }

    // ========================================================================
    // COMPILATION (OFF + ON)
    // ========================================================================

    /**
     * Compile the SELECT statement to SQL + positional bindings.
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    public function compile(): array
    {
        return $this->compileWith($this->dialect());
    }

    public function toSql(): string
    {
        return $this->compile()[0];
    }

    /**
     * @return array<int, mixed>
     */
    public function getBindings(): array
    {
        return $this->compile()[1];
    }

    // ========================================================================
    // TERMINALS (ON mode only)
    // ========================================================================

    /**
     * @return array<int, array<string, mixed>>
     */
    public function get(): array
    {
        [$sql, $bindings] = $this->compile();

        return $this->requireConnection()->fetchAll($sql, $bindings);
    }

    /**
     * @return null|array<string, mixed>
     */
    public function first(): ?array
    {
        [$sql, $bindings] = $this->clone()->limit(1)->compile();

        return $this->requireConnection()->fetch($sql, $bindings);
    }

    /**
     * @return null|array<string, mixed>
     */
    public function find(mixed $id, string $column = 'id'): ?array
    {
        return $this->clone()->where($column, $id)->first();
    }

    public function value(string $column): mixed
    {
        $row = $this->clone()->select($column)->first();

        return $row[$this->resultKey($column)] ?? null;
    }

    /**
     * @return array<int|string, mixed>
     */
    public function pluck(string $column, ?string $key = null): array
    {
        $columns = $key === null ? [$column] : [$column, $key];
        $rows = $this->clone()->select(...$columns)->get();

        $valueKey = $this->resultKey($column);
        $indexKey = $key === null ? null : $this->resultKey($key);

        $result = [];
        foreach ($rows as $row) {
            if ($indexKey === null) {
                $result[] = $row[$valueKey] ?? null;

                continue;
            }

            /** @var array-key $pluckKey */
            $pluckKey = $row[$indexKey];
            $result[$pluckKey] = $row[$valueKey] ?? null;
        }

        return $result;
    }

    public function count(): int
    {
        $connection = $this->requireConnection();
        $dialect = $this->dialect();

        if ($this->groups !== [] || $this->havings !== [] || $this->unions !== []) {
            // A grouped query counts its groups and a union its combined rows,
            // not the rows of the first select: count the rows of the compiled
            // select itself (its order, bounds and lock do not change the number).
            $inner = $this->clone();
            $inner->orders = [];
            $inner->limit = null;
            $inner->offset = null;
            $inner->lockMode = null;
            [$innerSql, $innerBindings] = $inner->compile();

            $row = $connection->fetch(
                'SELECT COUNT(*) AS aggregate FROM (' . $innerSql . ') AS aggregate_sub',
                $innerBindings,
            );

            return (int) ($row['aggregate'] ?? 0);
        }

        [$whereSql, $bindings] = $this->compileWheresBody($dialect);
        $where = $whereSql !== '' ? ' WHERE ' . $whereSql : '';
        $from = $this->compileFrom($dialect);

        if ($this->distinct) {
            // COUNT(DISTINCT *) is invalid SQL; wrap the distinct projection in a
            // subquery so the count honours DISTINCT over the selected columns —
            // works for one column or many, portably across engines.
            $sql = sprintf(
                'SELECT COUNT(*) AS aggregate FROM (SELECT DISTINCT %s FROM %s%s) AS aggregate_sub',
                $this->compileColumns($dialect),
                $from,
                $where,
            );
        } else {
            $sql = 'SELECT COUNT(*) AS aggregate FROM ' . $from . $where;
        }

        $row = $connection->fetch($sql, $bindings);

        return (int) ($row['aggregate'] ?? 0);
    }

    public function exists(): bool
    {
        return $this->clone()->limit(1)->get() !== [];
    }

    /**
     * @return Page<array<string, mixed>>
     */
    public function paginate(int $page, int $perPage): Page
    {
        $page = max(1, $page);
        $perPage = max(1, $perPage);

        $total = $this->count();
        $items = $this->clone()->forPage($page, $perPage)->get();

        return new Page($items, $total, $page, $perPage, true);
    }

    /**
     * Insert a single record and return the new primary key.
     *
     * Every key of $values must be a bare column name; the keys are checked
     * here, before the record reaches the connection, so an adapter that
     * writes them into SQL unchecked never sees a rejected key.
     *
     * @param array<string, mixed> $values
     */
    public function insert(array $values): int
    {
        $connection = $this->requireConnection();

        foreach (array_keys($values) as $column) {
            SqlIdentifier::name((string) $column);
        }

        return $connection->insert($this->table, $values);
    }

    /**
     * Update all rows matching the current WHERE and return the affected count.
     *
     * A query with no condition of the caller is refused, because it would
     * change every row: {@see self::updateAll()} is the call that says so. A
     * condition that a global scope adds does not count.
     *
     * A {@see self::limit()}, with the {@see self::orderBy()} before it, holds
     * where the connection supports {@see Capability::UpdateLimit} (MySQL and
     * MariaDB), so `->where('state', 'open')->orderBy('id')->limit(1)->update()`
     * changes the first open row by id; without an orderBy() the row the limit
     * picks is not specified. Elsewhere it throws, because the statement would
     * change every matching row.
     *
     * An {@see self::offset()} or a join throws: an UPDATE writes neither, so
     * the statement would change other rows than the ones the builder names.
     *
     * Returns the number of rows affected as reported by the driver; 0 means
     * no row matched or changed; MySQL-family drivers report changed rows, not
     * matched rows, as Doctrine does.
     *
     * @param array<string, mixed> $values
     *
     * @throws LogicException when the caller wrote no condition
     */
    public function update(array $values): int
    {
        $this->assertSingleTableWrite('update');
        $this->assertCallerCondition('update');

        return $this->updateAll($values);
    }

    /**
     * Update every row the query reaches, also with no condition, and return the
     * affected count. The conditions the query does have, such as the ones of a
     * global scope, still apply. The rest is as in {@see self::update()}.
     *
     * @param array<string, mixed> $values
     */
    public function updateAll(array $values): int
    {
        $this->assertSingleTableWrite('updateAll');

        if ($values === []) {
            return 0;
        }

        $connection = $this->requireConnection();
        $dialect = $this->dialect();

        $assignments = [];
        $bindings = [];
        foreach ($values as $column => $value) {
            $assignments[] = $this->wrapPath($dialect, SqlIdentifier::column((string) $column)) . ' = ?';
            $bindings[] = $value;
        }

        $sql = 'UPDATE ' . $this->wrapTable($dialect, $this->table) . ' SET ' . implode(', ', $assignments);

        [$whereSql, $whereBindings] = $this->compileWheresBody($dialect);
        if ($whereSql !== '') {
            $sql .= ' WHERE ' . $whereSql;
            array_push($bindings, ...$whereBindings);
        }

        if ($this->limit !== null) {
            if (!$connection->supports(Capability::UpdateLimit)) {
                throw new LogicException('update() with limit() needs a connection that supports UPDATE ... LIMIT (Capability::UpdateLimit); this one would change every matching row. Select the ids first, then update them with whereIn().');
            }

            $sql .= $this->compileOrders($dialect) . $dialect->limitOffset($this->limit, null);
        }

        return $connection->execute($sql, $bindings);
    }

    /**
     * Delete all rows matching the current WHERE and return the affected count.
     *
     * A query with no condition of the caller is refused, because it would
     * remove every row: {@see self::deleteAll()} is the call that says so. A
     * condition that a global scope adds does not count.
     *
     * An {@see self::offset()} or a join throws: a DELETE writes neither, so
     * the statement would remove other rows than the ones the builder names.
     * A {@see self::limit()}, with the {@see self::orderBy()} before it, holds
     * where the connection supports {@see Capability::UpdateLimit}; elsewhere it
     * throws, because the statement would remove every matching row.
     *
     * Returns the number of rows affected as reported by the driver; 0 means
     * no row matched or changed; MySQL-family drivers report changed rows, not
     * matched rows, as Doctrine does.
     *
     * @throws LogicException when the caller wrote no condition
     */
    public function delete(): int
    {
        $this->assertSingleTableWrite('delete');
        $this->assertCallerCondition('delete');

        return $this->deleteAll();
    }

    /**
     * Delete every row the query reaches, also with no condition, and return the
     * affected count. The conditions the query does have, such as the ones of a
     * global scope, still apply. The rest is as in {@see self::delete()}.
     */
    public function deleteAll(): int
    {
        $this->assertSingleTableWrite('deleteAll');

        $connection = $this->requireConnection();
        $dialect = $this->dialect();

        $sql = 'DELETE FROM ' . $this->wrapTable($dialect, $this->table);

        [$whereSql, $bindings] = $this->compileWheresBody($dialect);
        if ($whereSql !== '') {
            $sql .= ' WHERE ' . $whereSql;
        }

        if ($this->limit !== null) {
            if (!$connection->supports(Capability::UpdateLimit)) {
                throw new LogicException('delete() with limit() needs a connection that supports DELETE ... LIMIT (Capability::UpdateLimit); this one would remove every matching row. Select the ids first, then delete them with whereIn().');
            }

            $sql .= $this->compileOrders($dialect) . $dialect->limitOffset($this->limit, null);
        }

        return $connection->execute($sql, $bindings);
    }

    /**
     * Insert a single record and return the new primary key (alias of insert()).
     *
     * @param array<string, mixed> $values
     */
    public function insertGetId(array $values): int
    {
        return $this->insert($values);
    }

    /**
     * Update rows matching $attributes, or insert $attributes merged with
     * $values when none match. Whether a row exists is decided by exists() on
     * $attributes, as Laravel does; the affected-row count of the update never
     * decides the result, because MySQL-family drivers report changed rows and
     * an update that leaves the row as it was counts 0 there. Returns true in
     * both branches. The update is limited to one row, as Laravel's, where the
     * connection supports {@see Capability::UpdateLimit}; elsewhere every row
     * matching $attributes is updated. An identical row returns true (Laravel
     * returns the update's result, false on MySQL-family drivers).
     *
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $values
     */
    public function updateOrInsert(array $attributes, array $values = []): bool
    {
        $query = $this->clone();
        foreach ($attributes as $column => $value) {
            $query = $query->where($column, $value);
        }

        if (!$query->exists()) {
            $this->insert(array_merge($attributes, $values));

            return true;
        }

        if ($values !== []) {
            // One row, as Illuminate, where the engine can say so.
            $one = $this->requireConnection()->supports(Capability::UpdateLimit) ? $query->limit(1) : $query;
            $one->updateAll($values);
        }

        return true;
    }

    /**
     * Insert one or many rows, updating the conflicting columns when a row
     * collides on the $uniqueBy key(s). $rows may be a single row or a list of
     * rows sharing the same columns; $update defaults to every column that is
     * not part of $uniqueBy. Engine-specific SQL comes from the dialect
     * ({@see SqlDialectInterface::upsertClause()}); callers needing portability
     * can gate on supports(Capability::Upsert). Returns the number of rows
     * affected as reported by the driver; MySQL-family drivers report changed
     * rows, not matched rows, as Doctrine does.
     *
     * @param array<int, array<string, mixed>>|array<string, mixed> $rows
     * @param list<string>|string                                   $uniqueBy
     * @param null|list<string>                                     $update
     */
    public function upsert(array $rows, array|string $uniqueBy, ?array $update = null): int
    {
        if ($rows === []) {
            return 0;
        }

        if (!array_is_list($rows)) {
            $rows = [$rows];
        }

        /** @var array<int, array<string, mixed>> $rows */
        $columns = array_map(static fn (int|string $column): string => SqlIdentifier::name((string) $column), array_keys($rows[0]));
        $uniqueBy = array_map(SqlIdentifier::name(...), is_string($uniqueBy) ? [$uniqueBy] : $uniqueBy);
        $update = $update === null
            ? array_values(array_diff($columns, $uniqueBy))
            : array_map(SqlIdentifier::name(...), $update);

        $connection = $this->requireConnection();
        $dialect = $this->dialect();

        $rowPlaceholder = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $valuesSql = implode(', ', array_fill(0, count($rows), $rowPlaceholder));

        $bindings = [];
        foreach ($rows as $row) {
            foreach ($columns as $column) {
                $bindings[] = $row[$column] ?? null;
            }
        }

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES %s%s',
            $this->wrapTable($dialect, $this->table),
            implode(', ', array_map($dialect->quoteIdentifier(...), $columns)),
            $valuesSql,
            $dialect->upsertClause($uniqueBy, $update),
        );

        return $connection->execute($sql, $bindings);
    }

    /**
     * Sum of a column over the matched rows (0 when none match).
     *
     * A sum with a decimal point, or too large for an `int`, is the text that the
     * database gave, so the one of a `decimal` column stays exact. SQLite, and an
     * approximate column, may give a `float`.
     */
    public function sum(string $column): float|int|string
    {
        return $this->numericAggregate('SUM', $column) ?? 0;
    }

    /**
     * Average of a column over the matched rows (null when none match), as
     * {@see sum()} gives it, with the decimal places that the database chose.
     */
    public function avg(string $column): float|int|string|null
    {
        return $this->numericAggregate('AVG', $column);
    }

    /**
     * Minimum value of a column over the matched rows (null when none match).
     */
    public function min(string $column): mixed
    {
        return $this->rawAggregate('MIN', $column);
    }

    /**
     * Maximum value of a column over the matched rows (null when none match).
     */
    public function max(string $column): mixed
    {
        return $this->rawAggregate('MAX', $column);
    }

    // ========================================================================
    // STREAMING (ON mode only)
    // ========================================================================

    /**
     * Stream the matched rows one at a time from a single query, keeping memory
     * flat. Requires a connection that supports {@see Capability::Streaming}.
     *
     * @return iterable<int, array<string, mixed>>
     */
    public function cursor(): iterable
    {
        $connection = $this->requireConnection();

        if (!$connection->supports(Capability::Streaming)) {
            throw new LogicException(
                'This connection does not support streaming cursors; use chunk() or lazy() instead.'
            );
        }

        [$sql, $bindings] = $this->compile();

        return $connection->cursor($sql, $bindings);
    }

    /**
     * Process the matched rows in pages of $size, invoking $callback with each
     * page (an array of rows). Return false from the callback to stop early:
     * chunk() then returns false; otherwise it returns true once every page is
     * processed.
     *
     * @param callable(array<int, array<string, mixed>>): mixed $callback
     */
    public function chunk(int $size, callable $callback): bool
    {
        $this->requireOrderForPaging('chunk');

        $size = max(1, $size);
        $page = 1;

        do {
            $results = $this->clone()->forPage($page, $size)->get();
            $count = count($results);

            if ($count === 0) {
                break;
            }

            if ($callback($results) === false) {
                return false;
            }

            ++$page;
        } while ($count === $size);

        return true;
    }

    /**
     * Lazily yield the matched rows one at a time, fetching them in pages of
     * $chunkSize under the hood. Portable: no STREAMING capability required.
     *
     * @return iterable<int, array<string, mixed>>
     */
    public function lazy(int $chunkSize = 1000): iterable
    {
        // Checked here, not inside the generator, so the error surfaces at the call.
        $this->requireOrderForPaging('lazy');

        return $this->lazyPages(max(1, $chunkSize));
    }

    public function getConnection(): ?ConnectionAdapterInterface
    {
        return $this->connection;
    }

    public function getTable(): string
    {
        return $this->table;
    }

    /**
     * A copy that no later call on either builder can affect, as
     * Illuminate\Database\Query\Builder::clone(). Branch a shared base with it.
     */
    public function clone(): static
    {
        return clone $this;
    }

    /**
     * The number of top-level WHERE conditions.
     *
     * @internal used by ModelQuery to group the conditions a scope adds
     */
    public function countWheres(): int
    {
        return count($this->wheres);
    }

    /**
     * Group the conditions added after the first $count, and the ones before
     * them when those contain an `or`, as Laravel's
     * `Eloquent\Builder::addNewWheresWithinGroup()`. A caller's `orWhere()`
     * cannot escape a scope: `where(a)->orWhere(b)` plus a scope `t = ?`
     * compiles to `(a or b) and t = ?`. Each group joins with `and`.
     *
     * @internal used by ModelQuery for global and local scopes
     */
    public function nestWheresFrom(int $count): void
    {
        $before = array_slice($this->wheres, 0, $count);
        $after = array_slice($this->wheres, $count);

        $this->wheres = [];

        foreach ([$before, $after] as $slice) {
            if ($slice === []) {
                continue;
            }

            if (!in_array('or', array_column($slice, 'boolean'), true)) {
                array_push($this->wheres, ...$slice);

                continue;
            }

            $group = new self($this->table, $this->connection);
            $group->wheres = $slice;
            $this->wheres[] = ['type' => 'nested', 'boolean' => 'and', 'query' => $group];
        }
    }

    /**
     * Say that every condition the builder holds now came from a global scope.
     * The next condition added to it is one of the caller.
     *
     * @internal used by ModelQuery, so a scope never counts as the caller's condition
     */
    public function markWheresAsScope(): void
    {
        $this->onlyScopeWheres = true;
    }

    /**
     * The plain columns that these conditions compare with a value of their own
     * (`=`, `IN`, `IS NULL`), every one of them joined by `and`. A group with an
     * `or`, an expression or another operator names none.
     *
     * @internal for the write by id of a model (FW-013)
     *
     * @return list<string>
     */
    public function columnsHeldByValue(): array
    {
        $columns = [];

        foreach ($this->wheres as $where) {
            if ('or' === $where['boolean'] && \count($this->wheres) > 1) {
                return [];
            }
        }

        foreach ($this->wheres as $where) {
            if ('nested' === $where['type'] && $where['query'] instanceof self) {
                $columns = [...$columns, ...$where['query']->columnsHeldByValue()];

                continue;
            }

            $byValue = ('basic' === $where['type'] && Operator::Eq === $where['operator'])
                || (\in_array($where['type'], ['in', 'null'], true) && !($where['not'] ?? false));

            if ($byValue && \is_string($where['column'])) {
                $columns[] = $where['column'];
            }
        }

        return $columns;
    }

    /**
     * A builder of the same table with only the joins and the conditions that
     * this one has beyond `$before`, which is an earlier copy of it.
     *
     * @internal used by ModelQuery to keep what the global scopes added
     */
    public function addedSince(self $before): self
    {
        $added = new self($this->table, $this->connection);
        $added->wheres = array_slice($this->wheres, count($before->wheres));
        $added->joins = array_slice($this->joins, count($before->joins));

        return $added;
    }

    /**
     * Compile with $dialect: a union member is written in the dialect of the
     * query that owns the union, not in its own (an OFF-mode member has none).
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function compileWith(SqlDialectInterface $dialect): array
    {
        $columns = ($this->distinct ? 'DISTINCT ' : '') . $this->compileColumns($dialect);
        $sql = 'SELECT ' . $columns . ' FROM ' . $this->compileFrom($dialect);

        [$whereSql, $bindings] = $this->compileWheresBody($dialect);
        if ($whereSql !== '') {
            $sql .= ' WHERE ' . $whereSql;
        }

        $sql .= $this->compileGroups($dialect);

        [$havingSql, $havingBindings] = $this->compileHavingsBody($dialect);
        if ($havingSql !== '') {
            $sql .= ' HAVING ' . $havingSql;
            array_push($bindings, ...$havingBindings);
        }

        // With a union, the order and bounds of this builder apply to the
        // combined result, so they follow the last part (an ORDER BY or LIMIT
        // before a UNION is invalid SQL).
        foreach ($this->unions as $index => $union) {
            [$unionSql, $unionBindings] = $union['query']->compileWith($dialect);

            // A part with its own order or bounds must be a derived table:
            // parentheses around a compound member are not valid on SQLite.
            if ($union['query']->hasOrderOrBounds()) {
                $unionSql = sprintf(
                    'SELECT * FROM (%s) AS %s',
                    $unionSql,
                    $dialect->quoteIdentifier('union_part_' . ($index + 1)),
                );
            }

            $sql .= ($union['all'] ? ' UNION ALL ' : ' UNION ') . $unionSql;
            if ($unionBindings !== []) {
                array_push($bindings, ...$unionBindings);
            }
        }

        $sql .= $this->compileOrders($dialect);
        $sql .= $this->compileLimitOffset($dialect);
        $sql .= $this->compileLock($dialect);

        return [$sql, $bindings];
    }

    /**
     * The key a selected column has in a result row: its alias (`col AS alias`
     * or `col alias`), else the column name without its table qualifier.
     */
    private function resultKey(string $item): string
    {
        $parts = preg_split('/\s+/', trim($item)) ?: [$item];
        $name = end($parts);

        $dot = strrpos($name, '.');

        return $dot === false ? $name : substr($name, $dot + 1);
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    private function lazyPages(int $chunkSize): Generator
    {
        $page = 1;

        do {
            $results = $this->clone()->forPage($page, $chunkSize)->get();
            $count = count($results);

            foreach ($results as $row) {
                yield $row;
            }

            ++$page;
        } while ($count === $chunkSize);
    }

    /**
     * Paging by OFFSET without an ORDER BY can repeat or skip rows between
     * pages, so chunk() and lazy() refuse it, as Laravel's builder does.
     */
    private function requireOrderForPaging(string $method): void
    {
        if ($this->orders === []) {
            throw new LogicException(sprintf('%s() requires an order: add orderBy() so the pages are stable.', $method));
        }
    }

    private function whereNested(Closure $callback, string $boolean): static
    {
        $nested = new self($this->table, $this->connection);
        $callback($nested);

        // As Laravel's addNestedWhereQuery(): an empty group adds nothing.
        if ($nested->wheres === []) {
            return $this;
        }

        return $this->pushWhere([
            'type' => 'nested',
            'boolean' => $this->normalizeBoolean($boolean),
            'query' => $nested,
        ]);
    }

    // ========================================================================
    // INTERNAL
    // ========================================================================

    /**
     * A column reference checked against the allowlist, or an Expression's
     * text as given.
     */
    private function columnOrExpression(Expression|string $column): Expression|string
    {
        return $column instanceof Expression ? $column : SqlIdentifier::column($column);
    }

    /**
     * A select item checked against the allowlist, or an Expression's text as
     * given.
     */
    private function selectItem(Expression|string $item): Expression|string
    {
        return $item instanceof Expression ? $item : SqlIdentifier::selectItem($item);
    }

    /**
     * A validated dotted path with each segment quoted by the dialect; a `*`
     * segment stays bare (`*`, `table.*`). When the qualifier is a known table
     * of the query (the base table or an un-aliased joined table, by logical
     * name) it is written as the dialect writes the table, so a qualified
     * column matches FROM and JOIN under a prefix; an alias stays as written.
     */
    private function wrapPath(SqlDialectInterface $dialect, string $path): string
    {
        $segments = explode('.', $path);
        $last = array_pop($segments);
        $qualifier = implode('.', $segments);

        $wrapped = $segments !== [] && in_array($qualifier, $this->knownTables(), true)
            ? $this->quoteSegments($dialect, $dialect->table($qualifier))
            : $this->quoteSegments($dialect, $qualifier);

        $last = $last === '*' ? '*' : $dialect->quoteIdentifier($last);

        return $wrapped === '' ? $last : $wrapped . '.' . $last;
    }

    /**
     * Each dotted segment quoted by the dialect; `*` stays bare.
     */
    private function quoteSegments(SqlDialectInterface $dialect, string $path): string
    {
        if ($path === '') {
            return '';
        }

        return implode('.', array_map(
            static fn (string $segment): string => $segment === '*' ? '*' : $dialect->quoteIdentifier($segment),
            explode('.', $path),
        ));
    }

    /**
     * Logical names a qualified column may use: the base table and every
     * joined table that has no alias (an aliased table is only reachable by its
     * alias).
     *
     * @return list<string>
     */
    private function knownTables(): array
    {
        $tables = [$this->table];
        foreach ($this->joins as $join) {
            if (!isset($join['alias'])) {
                $tables[] = $join['table'];
            }
        }

        return $tables;
    }

    /**
     * A table name as the dialect writes it, each dotted segment quoted.
     */
    private function wrapTable(SqlDialectInterface $dialect, string $logicalName): string
    {
        return $this->quoteSegments($dialect, $dialect->table($logicalName));
    }

    /**
     * A column reference quoted per segment, or an Expression written verbatim.
     */
    private function wrapRef(SqlDialectInterface $dialect, Expression|string $ref): string
    {
        return $ref instanceof Expression ? $ref->getValue() : $this->wrapPath($dialect, $ref);
    }

    /**
     * A select item: an Expression verbatim, otherwise the checked path (or
     * `*`) with its optional alias, each name quoted by the dialect.
     */
    private function wrapSelectItem(SqlDialectInterface $dialect, Expression|string $item): string
    {
        if ($item instanceof Expression) {
            return $item->getValue();
        }

        if (preg_match('/^(\S+?)(?:\s+(?:AS\s+)?(\S+))?$/Di', $item, $matches) !== 1) {
            return $this->wrapPath($dialect, $item);
        }

        $wrapped = $this->wrapPath($dialect, $matches[1]);

        return isset($matches[2])
            ? $wrapped . ' AS ' . $dialect->quoteIdentifier($matches[2])
            : $wrapped;
    }

    private function compileColumns(SqlDialectInterface $dialect): string
    {
        return implode(', ', array_map(fn (Expression|string $item): string => $this->wrapSelectItem($dialect, $item), $this->columns));
    }

    private function addJoin(string $type, string $table, string $first, string $operator, string $second, ?string $alias = null): static
    {
        [$table, $inlineAlias] = SqlIdentifier::joinTarget($table);
        $alias = $alias !== null ? SqlIdentifier::alias($alias) : $inlineAlias;
        $first = SqlIdentifier::column($first);
        $operator = SqlIdentifier::joinOperator($operator);
        $second = SqlIdentifier::column($second);

        return $this->copy(function (self $q) use ($type, $table, $first, $operator, $second, $alias): void {
            $join = [
                'type' => $type,
                'table' => $table,
                'first' => $first,
                'operator' => $operator,
                'second' => $second,
            ];

            if ($alias !== null) {
                $join['alias'] = $alias;
            }

            $q->joins[] = $join;
        });
    }

    /**
     * @param array<string, mixed> $where
     */
    private function pushWhere(array $where): static
    {
        return $this->copy(function (self $q) use ($where): void {
            $q->wheres[] = $where;
            $q->onlyScopeWheres = false;
        });
    }

    private function compileFrom(SqlDialectInterface $dialect): string
    {
        $from = $this->wrapTable($dialect, $this->table);

        foreach ($this->joins as $join) {
            $table = $this->wrapTable($dialect, $join['table']);
            if (isset($join['alias'])) {
                $table .= ' ' . $dialect->quoteIdentifier($join['alias']);
            }

            $from .= sprintf(
                ' %s JOIN %s ON %s %s %s',
                strtoupper($join['type']),
                $table,
                $this->wrapPath($dialect, $join['first']),
                $join['operator'],
                $this->wrapPath($dialect, $join['second']),
            );
        }

        return $from;
    }

    /**
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function compileWheresBody(SqlDialectInterface $dialect): array
    {
        if ($this->wheres === []) {
            return ['', []];
        }

        $parts = [];
        $bindings = [];

        foreach ($this->wheres as $index => $where) {
            [$fragment, $fragmentBindings] = $this->compileWhere($dialect, $where);
            $prefix = $index === 0 ? '' : strtoupper((string) $where['boolean']) . ' ';
            $parts[] = $prefix . $fragment;
            array_push($bindings, ...$fragmentBindings);
        }

        return [implode(' ', $parts), $bindings];
    }

    /**
     * @param array<string, mixed> $where
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function compileWhere(SqlDialectInterface $dialect, array $where): array
    {
        return match ($where['type']) {
            'basic' => $this->compileBasicWhere($dialect, $where),
            'in' => $this->compileInWhere($dialect, $where),
            'between' => $this->compileBetweenWhere($dialect, $where),
            'null' => [sprintf('%s IS %sNULL', $this->wrapRef($dialect, $where['column']), $where['not'] ? 'NOT ' : ''), []],
            'column' => [sprintf('%s %s %s', $this->wrapRef($dialect, $where['first']), $where['operator'], $this->wrapRef($dialect, $where['second'])), []],
            'nested' => $this->compileNestedWhere($dialect, $where),
            default => throw new LogicException(sprintf('Unknown where type "%s".', (string) $where['type'])),
        };
    }

    /**
     * @param array<string, mixed> $where
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function compileBasicWhere(SqlDialectInterface $dialect, array $where): array
    {
        $operator = $where['operator'];
        $sqlOperator = $operator instanceof Operator ? $operator->value : (string) $operator;

        return [sprintf('%s %s ?', $this->wrapRef($dialect, $where['column']), $sqlOperator), [$where['value']]];
    }

    /**
     * @param array<string, mixed> $where
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function compileInWhere(SqlDialectInterface $dialect, array $where): array
    {
        /** @var array<int, mixed> $values */
        $values = $where['values'];

        if ($values === []) {
            // Empty IN: emit a self-contradictory (NOT IN -> always-true) predicate
            // so the query stays valid instead of throwing at compile time.
            return [$where['not'] ? '1 = 1' : '1 = 0', []];
        }

        $placeholders = implode(', ', array_fill(0, count($values), '?'));
        $keyword = $where['not'] ? 'NOT IN' : 'IN';

        return [sprintf('%s %s (%s)', $this->wrapRef($dialect, $where['column']), $keyword, $placeholders), $values];
    }

    /**
     * @param array<string, mixed> $where
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function compileBetweenWhere(SqlDialectInterface $dialect, array $where): array
    {
        $keyword = $where['not'] ? 'NOT BETWEEN' : 'BETWEEN';

        return [sprintf('%s %s ? AND ?', $this->wrapRef($dialect, $where['column']), $keyword), [$where['min'], $where['max']]];
    }

    /**
     * @param array<string, mixed> $where
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function compileNestedWhere(SqlDialectInterface $dialect, array $where): array
    {
        $nested = $where['query'];
        if (!$nested instanceof self) {
            throw new LogicException('Nested where must hold a QueryBuilder.');
        }

        // The group only holds wheres; it resolves qualifiers against the
        // joins of the query it sits in.
        $scoped = clone $nested;
        $scoped->joins = $this->joins;

        [$body, $bindings] = $scoped->compileWheresBody($dialect);

        return ['(' . $body . ')', $bindings];
    }

    /**
     * An UPDATE or DELETE of this builder writes its table and its WHERE only:
     * an offset or a join would be dropped from the statement, which would
     * then reach other rows than the builder names.
     */
    private function assertSingleTableWrite(string $terminal): void
    {
        if ($this->offset !== null) {
            throw new LogicException(sprintf('%s() does not take an offset(): the statement has no OFFSET, so it would reach other rows than the builder names.', $terminal));
        }

        if ($this->joins !== []) {
            throw new LogicException(sprintf('%s() does not take a join: the statement writes one table, so a condition on a joined column cannot run. Select the ids first, then %s whereIn() them.', $terminal, $terminal));
        }
    }

    /**
     * A write with no condition of the caller reaches every row, which is
     * usually a forgotten where(). A group that added no condition is none.
     */
    private function assertCallerCondition(string $terminal): void
    {
        if ($this->wheres !== [] && !$this->onlyScopeWheres) {
            return;
        }

        throw new LogicException(sprintf(
            '%s() needs a condition: the caller wrote none on "%s" (one that a global scope adds does not count), so it would reach every row. Write the condition with where(), or call %s to reach every row on purpose.',
            $terminal,
            $this->table,
            $terminal === 'delete' ? 'deleteAll()' : 'updateAll()',
        ));
    }

    private function compileOrders(SqlDialectInterface $dialect): string
    {
        if ($this->orders === []) {
            return '';
        }

        // The order of a union applies to the union result, whose columns are
        // named without a table qualifier: PostgreSQL and SQLite refuse
        // `ORDER BY table.column` there.
        $union = $this->unions !== [];
        $parts = array_map(
            function (array $order) use ($dialect, $union): string {
                $column = $order['column'];

                if ($union && is_string($column)) {
                    $dot = strrpos($column, '.');
                    $column = $dot === false ? $column : substr($column, $dot + 1);
                }

                return $this->wrapRef($dialect, $column) . ' ' . $order['direction'];
            },
            $this->orders,
        );

        return ' ORDER BY ' . implode(', ', $parts);
    }

    private function compileLimitOffset(SqlDialectInterface $dialect): string
    {
        return $dialect->limitOffset($this->limit, $this->offset);
    }

    private function hasOrderOrBounds(): bool
    {
        return $this->orders !== [] || $this->limit !== null || $this->offset !== null || $this->lockMode !== null;
    }

    private function compileLock(SqlDialectInterface $dialect): string
    {
        return $this->lockMode === null ? '' : $dialect->lockClause($this->lockMode);
    }

    private function compileGroups(SqlDialectInterface $dialect): string
    {
        return $this->groups === [] ? '' : ' GROUP BY ' . implode(', ', array_map(fn (Expression|string $group): string => $this->wrapRef($dialect, $group), $this->groups));
    }

    /**
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function compileHavingsBody(SqlDialectInterface $dialect): array
    {
        if ($this->havings === []) {
            return ['', []];
        }

        $parts = [];
        $bindings = [];

        foreach ($this->havings as $index => $having) {
            $prefix = $index === 0 ? '' : strtoupper($having['boolean']) . ' ';
            $parts[] = $prefix . sprintf('%s %s ?', $this->wrapRef($dialect, $having['column']), $having['operator']);
            $bindings[] = $having['value'];
        }

        return [implode(' ', $parts), $bindings];
    }

    /**
     * Run a single-value aggregate (SUM/AVG/MIN/MAX) over the matched rows,
     * honouring the current WHERE, and return the raw driver value (or null).
     */
    private function rawAggregate(string $function, string $column): mixed
    {
        $column = SqlIdentifier::column($column);
        $connection = $this->requireConnection();
        $dialect = $this->dialect();

        [$whereSql, $bindings] = $this->compileWheresBody($dialect);
        $where = $whereSql !== '' ? ' WHERE ' . $whereSql : '';

        $sql = sprintf('SELECT %s(%s) AS aggregate FROM %s%s', $function, $this->wrapPath($dialect, $column), $this->compileFrom($dialect), $where);

        $row = $connection->fetch($sql, $bindings);

        return $row['aggregate'] ?? null;
    }

    /**
     * Like {@see rawAggregate()}, with a whole number as `int`: a driver may give
     * it as text. Any other text stays as it came, since a `float` would lose
     * digits. Null when no rows matched.
     */
    private function numericAggregate(string $function, string $column): float|int|string|null
    {
        $value = $this->rawAggregate($function, $column);

        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            $whole = filter_var($value, FILTER_VALIDATE_INT);

            return $whole === false ? $value : $whole;
        }

        return null;
    }

    private function resolveComparisonOperator(mixed $operator): Operator
    {
        if ($operator instanceof Operator) {
            $resolved = $operator;
        } else {
            $candidate = (string) $operator;
            // Illuminate accepts `!=` as the not-equal operator.
            $candidate = $candidate === '!=' ? Operator::Neq->value : $candidate;
            $resolved = Operator::tryFrom($candidate) ?? Operator::tryFrom(strtoupper($candidate));
        }

        if (!$resolved instanceof Operator || !isset(self::COMPARISON_OPERATORS[$resolved->value])) {
            throw new InvalidArgumentException(
                'where() supports comparison operators only (=, <>, >, >=, <, <=, LIKE); '
                . 'use whereIn/whereNotIn, whereBetween or whereNull for set, range and null predicates.'
            );
        }

        return $resolved;
    }

    private function normalizeBoolean(string $boolean): string
    {
        $normalized = strtolower($boolean);

        return $normalized === 'or' ? 'or' : 'and';
    }

    private function dialect(): SqlDialectInterface
    {
        return $this->connection?->dialect() ?? new StandardSqlDialect();
    }

    private function requireConnection(): ConnectionAdapterInterface
    {
        if (!$this->connection instanceof ConnectionAdapterInterface) {
            throw new LogicException(
                'This query builder is in OFF mode (no connection). Use compile()/toSql() to inspect SQL, '
                . 'or build it with on()/a Model to execute terminals.'
            );
        }

        return $this->connection;
    }

    /**
     * Apply $modifier to the receiver and return it (the builder is mutable).
     *
     * @param Closure(static): void $modifier
     */
    private function copy(Closure $modifier): static
    {
        $modifier($this);

        return $this;
    }
}
