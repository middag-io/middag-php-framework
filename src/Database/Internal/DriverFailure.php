<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database\Internal;

use Exception;
use PDOException;
use ReflectionProperty;

/**
 * The error of the driver, without the values of the rows.
 *
 * The text of a server can hold what somebody wrote: the whole row in the
 * `DETAIL` of PostgreSQL, and the repeated value in MySQL. The log writes the
 * causes of an exception, so the cause that the library gives keeps the SQLSTATE,
 * the number of the driver and the names of the table and of the column, and no
 * value.
 *
 * @internal
 */
final class DriverFailure
{
    private const string HIDDEN = '[REDACTED]';

    private function __construct() {}

    public static function withoutValues(PDOException $failure): PDOException
    {
        $message = self::text($failure->getMessage());

        if ($message === $failure->getMessage() && ($failure->errorInfo === null || self::text((string) ($failure->errorInfo[2] ?? '')) === (string) ($failure->errorInfo[2] ?? ''))) {
            return $failure;
        }

        $copy = new PDOException($message);
        $copy->errorInfo = $failure->errorInfo;

        if (isset($copy->errorInfo[2])) {
            $copy->errorInfo[2] = self::text((string) $copy->errorInfo[2]);
        }

        // PDO gives the SQLSTATE, a text, which the constructor does not take.
        (new ReflectionProperty(Exception::class, 'code'))->setValue($copy, $failure->getCode());

        return $copy;
    }

    private static function text(string $message): string
    {
        foreach ([
            // MySQL and MariaDB: `Duplicate entry 'abc' for key 'name'`, `Incorrect integer value: 'abc' for column 'age'`.
            '/(?<=Duplicate entry |value: |value )\'.*\'(?= for (?:key|column|function)\b)/s' => self::HIDDEN,
            '/(?<=value: )\'.*\'(?= at row \d)/s' => self::HIDDEN,
            // The piece of the statement beside an error of syntax.
            '/(?<=near )(?:\'.*\'(?= at line \d)|".*"(?=: syntax error))/s' => self::HIDDEN,
            // PostgreSQL gives its first sentence in one line, and the row, the
            // statement and the hint in the next ones, in the language of the server.
            '/\R.*$/s' => '',
            // What is left of a value: `invalid input syntax for type integer: "abc"`.
            '/(?<=Duplicate entry |value: |value |near )\'.*$/' => self::HIDDEN,
            '/(?<=: |near |value )".*$/' => self::HIDDEN,
        ] as $shape => $instead) {
            $message = preg_replace($shape, $instead, $message) ?? self::HIDDEN;
        }

        return $message;
    }
}
