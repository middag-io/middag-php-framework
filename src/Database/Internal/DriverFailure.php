<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database\Internal;

use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\DriverException;
use Exception;
use PDOException;
use ReflectionProperty;
use Throwable;

/**
 * The error of the driver, without the values of the rows.
 *
 * The text of a server can hold what somebody wrote: the whole row in the
 * `DETAIL` of PostgreSQL, the repeated value in MySQL, and anything in the text of
 * a trigger. The log writes the causes of an exception, so the cause that the
 * library gives keeps only what is known to have no value: the SQLSTATE and its
 * description, which PDO writes from a list of its own, the number of the driver,
 * and a sentence of {@see self::KNOWN} with the names of the table, the column or
 * the key. Any other sentence leaves, as one in another language.
 *
 * @internal
 */
final class DriverFailure
{
    /** A name of the schema, with the ones before it. */
    private const string NAME = '[A-Za-z_][\w$-]*(?:\.[A-Za-z_][\w$-]*)*';

    /** The same in MySQL and MariaDB, where each part may have its own quotes. */
    private const string QUOTED = '`?[A-Za-z_][\w$-]*`?(?:\.`?[A-Za-z_][\w$-]*`?)*';

    /**
     * The whole sentence of the server, and what stays of it. `%n` is a name and
     * `%q` is one that may have quotes inside. A column that does not exist is not
     * here: a value that lost its quotes in the statement is told as one.
     */
    private const array KNOWN = [
        // PostgreSQL.
        'duplicate key value violates unique constraint "(?<a>%n)"' => 'duplicate key value violates unique constraint "{a}"',
        'null value in column "(?<a>%n)" of relation "(?<b>%n)" violates not-null constraint' => 'null value in column "{a}" of relation "{b}" violates not-null constraint',
        '(?<c>insert or update|update or delete) on table "(?<a>%n)" violates (?:RESTRICT setting of )?foreign key constraint "(?<b>%n)".*' => '{c} on table "{a}" violates foreign key constraint "{b}"',
        'new row for relation "(?<a>%n)" violates check constraint "(?<b>%n)"' => 'new row for relation "{a}" violates check constraint "{b}"',
        'conflicting key value violates exclusion constraint "(?<a>%n)"' => 'conflicting key value violates exclusion constraint "{a}"',
        'relation "(?<a>%n)" (?<c>does not exist|already exists)' => 'relation "{a}" {c}',
        'permission denied for (?<c>table|schema|sequence) (?<a>%n)' => 'permission denied for {c} {a}',
        '(?<c>value too long for type [a-z ]+\(\d+\))' => '{c}',
        '(?<c>deadlock detected|division by zero|integer out of range|numeric field overflow|canceling statement due to (?:statement|lock) timeout|current transaction is aborted, commands ignored until end of transaction block)' => '{c}',
        // MySQL and MariaDB.
        "Duplicate entry '.*' for key '(?<a>%n)'" => "Duplicate entry for key '{a}'",
        "Column '(?<a>%n)' cannot be null" => "Column '{a}' cannot be null",
        "Field '(?<a>%n)' doesn't have a default value" => "Field '{a}' doesn't have a default value",
        '(?<c>Data too long|Data truncated|Out of range value) for column \'(?<a>%n)\' at row \d+' => "{c} for column '{a}'",
        'Incorrect (?<c>[a-z]+) value: \'.*\' for column (?:\'(?<a>%n)\'|(?<b>%q)) at row \d+' => "Incorrect {c} value for column '{a}{b}'",
        "Table '(?<a>%n)' (?<c>doesn't exist|already exists)" => "Table '{a}' {c}",
        'Cannot (?<c>add or update a child|delete or update a parent) row: a foreign key constraint fails \((?<a>%q), CONSTRAINT `(?<b>%n)` .*' => 'Cannot {c} row: the foreign key constraint {b} of {a} fails',
        'Check constraint \'(?<a>%n)\' is violated\.' => "Check constraint '{a}' is violated.",
        'CONSTRAINT `(?<a>%n)` failed for (?<b>%q)' => 'CONSTRAINT {a} failed for {b}',
        '(?<c>Deadlock found when trying to get lock; try restarting transaction|Lock wait timeout exceeded; try restarting transaction|MySQL server has gone away)' => '{c}',
        "Record has changed since last read in table '(?<a>%n)'(?:; try restarting transaction)?" => "Record has changed since last read in table '{a}'",
        // SQLite.
        '(?<c>UNIQUE|NOT NULL|CHECK) constraint failed: (?<a>%n(?:, %n)*)' => '{c} constraint failed: {a}',
        'no such table: (?<a>%n)' => 'no such table: {a}',
        'table (?<a>%n) already exists' => 'table {a} already exists',
        '(?<c>FOREIGN KEY constraint failed|database is locked|attempt to write a readonly database|database or disk is full|disk I/O error|database disk image is malformed)' => '{c}',
    ];

    private function __construct() {}

    public static function withoutValues(PDOException $failure): PDOException
    {
        $told = isset($failure->errorInfo[2]) ? self::known((string) $failure->errorInfo[2], (string) $failure->errorInfo[0]) : null;
        $message = self::message($failure, $told);

        if ($message === $failure->getMessage() && $told === ($failure->errorInfo[2] ?? null)) {
            return $failure;
        }

        $copy = new PDOException($message);
        $copy->errorInfo = $failure->errorInfo;

        if (isset($copy->errorInfo[2])) {
            $copy->errorInfo[2] = $told;
        }

        // PDO gives the SQLSTATE, a text, which the constructor does not take.
        (new ReflectionProperty(Exception::class, 'code'))->setValue($copy, $failure->getCode());

        return $copy;
    }

    /**
     * The same class of Doctrine, which says whether to try again, and neither the
     * text of the server nor the statement with its values.
     */
    public static function ofDoctrine(DbalException $failure): Throwable
    {
        $cause = $failure;

        while ($cause instanceof Throwable && !$cause instanceof PDOException) {
            $cause = $cause->getPrevious();
        }

        // With no error of a server, the text is of Doctrine.
        if (!$cause instanceof PDOException) {
            return $failure;
        }

        $clean = self::withoutValues($cause);
        $class = $failure::class;

        return $failure instanceof DriverException ? new $class(PdoDriverException::new($clean), null) : $clean;
    }

    /**
     * `SQLSTATE[23505]: Unique violation: 7 ERROR:  ...`, up to the number, and the
     * sentence when it is known.
     */
    private static function message(PDOException $failure, ?string $told): string
    {
        $text = $failure->getMessage();

        if (preg_match('/^SQLSTATE\[(\w{5})\](?::? ?\[-?\d+\]|: [A-Za-z][A-Za-z ,()\'-]*: -?\d+)?/', $text, $head) !== 1) {
            // PDO refuses by itself, before any server.
            return preg_match('/^There is (?:no|already an) active transaction$/', $text) === 1 ? $text : 'The database refused it, and gave no SQLSTATE.';
        }

        $told ??= self::known(ltrim(substr($text, \strlen($head[0])), ' :'), $head[1]);

        return $head[0] . ($told === null ? '' : ' ' . $told);
    }

    private static function known(string $text, string $state): ?string
    {
        // The text of a trigger is of who wrote it, whatever it looks like.
        if (\in_array($state, ['P0001', '45000'], true)) {
            return null;
        }

        // PostgreSQL gives its sentence in one line, and the row and the statement in the next ones.
        $text = preg_replace(['/\R(?:DETAIL|HINT|CONTEXT|LINE \d+|QUERY|WHERE):.*$/s', '/^(?:ERROR|FATAL):\s+/'], '', $text) ?? '';

        foreach (self::KNOWN as $shape => $kept) {
            if (preg_match('/^' . strtr(str_replace('/', '\/', $shape), ['%n' => self::NAME, '%q' => self::QUOTED]) . '$/sD', $text, $match) === 1) {
                return strtr($kept, ['{a}' => $match['a'] ?? '', '{b}' => $match['b'] ?? '', '{c}' => $match['c'] ?? '']);
            }
        }

        return null;
    }
}
