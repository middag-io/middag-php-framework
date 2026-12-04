<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database;

use Middag\Framework\Database\Contract\SqlDialectInterface;

/**
 * PostgreSQL SQL dialect for the {@see PdoConnectionAdapter}.
 *
 * Mirrors the role of Laravel's `Illuminate\Database\Query\Grammars\PostgresGrammar`
 * for the idioms the query builder emits as text:
 *  - `limitOffset()` writes a bare `OFFSET n` when there is no limit (PostgreSQL
 *    accepts it, and neither the SQLite `LIMIT -1` nor the MySQL max-rows
 *    sentinel is valid there);
 *  - `lockClause()` writes `FOR UPDATE` or `FOR SHARE`;
 *  - `upsertClause()` writes `ON CONFLICT (...) DO UPDATE SET c = EXCLUDED.c`,
 *    or `DO NOTHING` when there is nothing to update.
 *
 * Identifiers are validated by {@see SqlIdentifier} and then quoted with
 * double quotes by `quoteIdentifier()`, so a reserved word (`user`) and a
 * mixed-case name (`createdAt`) are the column they name, not a function or a
 * folded lower-case name. `table()`, `compareText()` and `inClause()` are the
 * ANSI defaults with named placeholders.
 *
 * @api
 */
readonly class PostgresSqlDialect implements SqlDialectInterface
{
    public function table(string $logicalName): string
    {
        return $logicalName;
    }

    public function quoteIdentifier(string $segment): string
    {
        return '"' . str_replace('"', '""', $segment) . '"';
    }

    public function inClause(array $values, string $prefix = 'p'): array
    {
        if ($values === []) {
            // Match nothing: a self-contradictory predicate keeps callers' SQL valid.
            return ['IN (NULL) AND 1 = 0', []];
        }

        $placeholders = [];
        $params = [];

        foreach (array_values($values) as $index => $value) {
            $name = $prefix . $index;
            $placeholders[] = ':' . $name;
            $params[$name] = $value;
        }

        return ['IN (' . implode(', ', $placeholders) . ')', $params];
    }

    public function compareText(string $column): string
    {
        return $column;
    }

    public function limitOffset(?int $limit, ?int $offset): string
    {
        $hasLimit = $limit !== null && $limit >= 0;
        $hasOffset = $offset !== null && $offset > 0;

        if ($hasLimit && $hasOffset) {
            return ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }

        if ($hasLimit) {
            return ' LIMIT ' . $limit;
        }

        if ($hasOffset) {
            return ' OFFSET ' . $offset;
        }

        return '';
    }

    public function lockClause(string $mode): string
    {
        return match ($mode) {
            'share' => ' FOR SHARE',
            default => ' FOR UPDATE',
        };
    }

    public function upsertClause(array $uniqueBy, array $update): string
    {
        // Column names are written into the SQL text; refuse anything that is
        // not a bare identifier (throws InvalidArgumentException).
        $uniqueBy = array_map(fn (string $column): string => $this->quoteIdentifier(SqlIdentifier::name($column)), $uniqueBy);
        $update = array_map(fn (string $column): string => $this->quoteIdentifier(SqlIdentifier::name($column)), $update);

        $conflict = implode(', ', $uniqueBy);

        if ($update === []) {
            return sprintf(' ON CONFLICT (%s) DO NOTHING', $conflict);
        }

        $assignments = implode(', ', array_map(
            static fn (string $column): string => sprintf('%s = EXCLUDED.%s', $column, $column),
            $update,
        ));

        return sprintf(' ON CONFLICT (%s) DO UPDATE SET %s', $conflict, $assignments);
    }
}
