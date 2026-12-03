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

use InvalidArgumentException;

/**
 * Allowlist guard for the SQL identifiers the query layer writes into SQL text.
 *
 * Values always travel as bound parameters; identifiers (tables, columns,
 * aliases, the select list, GROUP BY / ORDER BY targets, join targets) cannot
 * be bound, so every one is checked against a closed grammar before any SQL is
 * built. A name is `[A-Za-z_][A-Za-z0-9_]*`; a path joins up to three names with
 * dots (`table.column`, `schema.table.column`). Anything else throws an
 * {@see InvalidArgumentException}, so input that does not match never reaches
 * the SQL string.
 *
 * Identifiers are validated, not quoted: the dialect contract has no quoting
 * hook, host dialects wrap table names in their own syntax (Moodle's `{name}`),
 * and quoting would make PostgreSQL identifiers case-sensitive. The grammar
 * leaves no character that could close an identifier or start a new token.
 *
 * @internal
 */
final class SqlIdentifier
{
    private const string NAME = '[A-Za-z_][A-Za-z0-9_]*';

    private const string AGGREGATES = 'COUNT|SUM|AVG|MIN|MAX';

    private const array JOIN_OPERATORS = ['=', '<>', '!=', '<', '<=', '>', '>='];

    private function __construct() {}

    /**
     * A table name: `table` or `schema.table`.
     */
    public static function table(string $table): string
    {
        if (preg_match('/^' . self::path(2) . '$/D', $table) !== 1) {
            throw self::invalid('table name', $table);
        }

        return $table;
    }

    /**
     * A column reference: `column`, `table.column` or `schema.table.column`.
     */
    public static function column(string $column): string
    {
        if (preg_match('/^' . self::path(3) . '$/D', $column) !== 1) {
            throw self::invalid('column name', $column);
        }

        return $column;
    }

    /**
     * A bare column name with no table qualifier, for column lists that name
     * columns of a single table (INSERT, UPDATE SET, ON CONFLICT, named
     * placeholders).
     */
    public static function name(string $name): string
    {
        if (preg_match('/^' . self::NAME . '$/D', $name) !== 1) {
            throw self::invalid('column name', $name);
        }

        return $name;
    }

    /**
     * A table or column alias: a single name.
     */
    public static function alias(string $alias): string
    {
        if (preg_match('/^' . self::NAME . '$/D', $alias) !== 1) {
            throw self::invalid('alias', $alias);
        }

        return $alias;
    }

    /**
     * A grouping/ordering/HAVING target: a column reference or an aggregate
     * over one (`COUNT(*)`, `SUM(amount)`, `COUNT(DISTINCT user_id)`).
     */
    public static function expression(string $expression): string
    {
        if (preg_match('/^(?:' . self::path(3) . '|' . self::aggregate() . ')$/Di', $expression) !== 1) {
            throw self::invalid('column expression', $expression);
        }

        return $expression;
    }

    /**
     * One select-list item: `*`, a column reference, `table.*`, or an
     * aggregate, optionally followed by `alias` or `AS alias` (not after a
     * wildcard).
     */
    public static function selectItem(string $item): string
    {
        $wildcard = '(?:' . self::NAME . '\.){0,2}\*';
        $aliasable = '(?:' . self::path(3) . '|' . self::aggregate() . ')(?:\s+(?:AS\s+)?' . self::NAME . ')?';

        if (preg_match('/^(?:' . $wildcard . '|' . $aliasable . ')$/Di', $item) !== 1) {
            throw self::invalid('select item', $item);
        }

        return $item;
    }

    /**
     * A join target: `table`, `table alias` or `table AS alias`.
     *
     * @return array{0: string, 1: null|string} [table, alias]
     */
    public static function joinTarget(string $target): array
    {
        $pattern = '/^(' . self::path(2) . ')(?:\s+(?:AS\s+)?(' . self::NAME . '))?$/Di';
        if (preg_match($pattern, $target, $matches) !== 1) {
            throw self::invalid('join table', $target);
        }

        $alias = $matches[2] ?? '';

        return [$matches[1], $alias === '' ? null : $alias];
    }

    /**
     * A join comparison operator: =, <>, !=, <, <=, > or >=.
     */
    public static function joinOperator(string $operator): string
    {
        if (!in_array($operator, self::JOIN_OPERATORS, true)) {
            throw self::invalid('join operator', $operator);
        }

        return $operator;
    }

    /**
     * An ORDER BY direction, normalised to lower case: asc or desc.
     */
    public static function direction(string $direction): string
    {
        $normalized = strtolower($direction);

        if ($normalized !== 'asc' && $normalized !== 'desc') {
            throw new InvalidArgumentException(sprintf('Order direction must be "asc" or "desc", got %s.', self::quote($direction)));
        }

        return $normalized;
    }

    private static function path(int $segments): string
    {
        return self::NAME . '(?:\.' . self::NAME . '){0,' . ($segments - 1) . '}';
    }

    private static function aggregate(): string
    {
        return '(?:COUNT\(\s*\*\s*\)|(?:' . self::AGGREGATES . ')\(\s*(?:DISTINCT\s+)?' . self::path(3) . '\s*\))';
    }

    private static function invalid(string $kind, string $value): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf(
            'Invalid SQL %s %s: identifiers must match [A-Za-z_][A-Za-z0-9_]* per dotted segment.',
            $kind,
            self::quote($value),
        ));
    }

    /**
     * Render a rejected value for an error message: JSON-escaped (no raw
     * quotes or control characters) and cut to 64 bytes.
     */
    private static function quote(string $value): string
    {
        if (strlen($value) > 64) {
            $value = substr($value, 0, 64) . '...';
        }

        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
