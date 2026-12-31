<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database\Schema;

use Middag\Framework\Exception\MiddagPersistenceException;

/**
 * The columns that an index or a key of a schema descriptor names, under the key
 * `fields`.
 *
 * `columns` names the columns of the table. In an index or in a key nothing
 * reads it, so it is refused: ignored, the index would have no column, and the
 * table would be created with no primary key.
 *
 * @internal
 */
final class DescriptorFields
{
    private function __construct() {}

    /**
     * Refuses the descriptor of a table before any DDL runs.
     *
     * @param array<string, mixed> $descriptor
     *
     * @throws MiddagPersistenceException when an index or a key uses `columns`
     */
    public static function check(array $descriptor): void
    {
        $table = (string) ($descriptor['name'] ?? '(unnamed)');

        foreach (['indexes' => 'index', 'keys' => 'key'] as $section => $kind) {
            foreach ($descriptor[$section] ?? [] as $entry) {
                if (is_array($entry)) {
                    self::refuseColumns($entry, $kind, $table);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $index
     *
     * @return non-empty-list<string>
     *
     * @throws MiddagPersistenceException when the index names no column, or uses `columns`
     */
    public static function ofIndex(array $index, string $table): array
    {
        self::refuseColumns($index, 'index', $table);
        $fields = self::fields($index);

        if ($fields === []) {
            throw new MiddagPersistenceException(sprintf(
                'The index "%s" of the table "%s" must name at least one column, in "fields".',
                $index['name'] ?? '(unnamed)',
                $table,
            ));
        }

        return $fields;
    }

    /**
     * Refuses to say nothing about an index that is there under the very name that was
     * said, without the name of the table that the library puts before it.
     *
     * One of any other name is not told, also over the same columns: a migration that
     * gives an index another name, and stopped in the middle, runs again.
     *
     * @param list<string>      $fields what the caller said
     * @param list<null|string> $found  what the index of that bare name covers
     * @param bool              $exact  whether the case of a name counts in this database
     *
     * @throws MiddagPersistenceException when it covers the columns that were said
     */
    public static function refuseIndexWithoutTheTable(string $table, string $index, string $name, array $fields, array $found, bool $exact = false): void
    {
        if (self::areTheSame($fields, $found, $exact)) {
            throw new MiddagPersistenceException(sprintf('The index of the table "%s" has the name "%s", and not "%s", which this library gives: nothing was dropped. Drop it with SQL.', $table, $index, $name));
        }
    }

    /**
     * Refuses to drop the index that was found under a name when it is not over the
     * columns that were said: one of the two is wrong, and nobody knows which.
     *
     * Only the names of the columns and their order are compared. How much of a column
     * the index covers does not count.
     *
     * @param list<string>      $fields what the caller said
     * @param list<null|string> $found  what the database has; null for an expression
     * @param bool              $exact  whether the case of a name counts in this database
     *
     * @throws MiddagPersistenceException
     */
    public static function refuseAnotherIndex(string $table, string $index, array $fields, array $found, bool $exact = false): void
    {
        if (self::areTheSame($fields, $found, $exact)) {
            return;
        }

        throw new MiddagPersistenceException(sprintf(
            'The index "%s" of the table "%s" covers (%s), and not (%s): nothing was dropped.',
            $index,
            $table,
            implode(', ', array_map(static fn (?string $name): string => $name ?? 'an expression', $found)),
            implode(', ', $fields),
        ));
    }

    /**
     * The columns of the composite PRIMARY KEY, or an empty list when no key is
     * typed `primary`.
     *
     * A foreign key, or a key with no `type`, is skipped: it is never taken as
     * the primary one, whatever the order of the keys.
     *
     * @param array<string, mixed> $descriptor
     *
     * @return list<string>
     */
    public static function ofPrimaryKey(array $descriptor): array
    {
        foreach ($descriptor['keys'] ?? [] as $key) {
            if (is_array($key) && ($key['type'] ?? null) === 'primary') {
                $fields = self::fields($key);

                if ($fields !== []) {
                    return $fields;
                }
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return list<string>
     */
    private static function fields(array $entry): array
    {
        $fields = $entry['fields'] ?? [];

        return is_array($fields) ? array_values(array_map(strval(...), $fields)) : [];
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function refuseColumns(array $entry, string $kind, string $table): void
    {
        if (array_key_exists('columns', $entry)) {
            throw new MiddagPersistenceException(sprintf(
                'The %s "%s" of the table "%s" uses "columns", which nothing reads. Write "fields".',
                $kind,
                $entry['name'] ?? '(unnamed)',
                $table,
            ));
        }
    }

    /**
     * @param list<string>      $fields
     * @param list<null|string> $found
     */
    private static function areTheSame(array $fields, array $found, bool $exact): bool
    {
        $fold = static fn (?string $name): ?string => $exact || $name === null ? $name : strtolower($name);

        return array_map($fold, $fields) === array_map($fold, $found);
    }
}
