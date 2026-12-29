<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database;

use Middag\Framework\Database\Internal\DriverFailure;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(DriverFailure::class)]
final class DriverFailureTest extends TestCase
{
    #[Test]
    #[DataProvider('texts')]
    public function theCauseKeepsTheNamesAndNoValue(string $told, string $kept): void
    {
        $failure = new PDOException('SQLSTATE[X]: ' . $told);
        $failure->errorInfo = ['23502', 7, $told];

        $cause = DriverFailure::withoutValues($failure);

        self::assertSame('SQLSTATE[X]: ' . $kept, $cause->getMessage());
        self::assertSame(['23502', 7, $kept], $cause->errorInfo);
        self::assertNull($cause->getPrevious());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function texts(): iterable
    {
        yield 'PostgreSQL, the whole row' => ["ERROR:  null value in column \"name\" of relation \"people\" violates not-null constraint\nDETAIL:  Failing row contains (1, null, ana@example.org).", 'ERROR:  null value in column "name" of relation "people" violates not-null constraint'];

        yield 'PostgreSQL in another language' => ["ERRO:  valor nulo na coluna \"name\"\nDETALHE:  Registro que falhou contém (1, null, ana@example.org).", 'ERRO:  valor nulo na coluna "name"'];

        yield 'PostgreSQL, a value of the wrong type' => ["ERROR:  invalid input syntax for type integer: \"ana\nmaria\"\nLINE 1: SELECT 'ana", 'ERROR:  invalid input syntax for type integer: [REDACTED]'];

        yield 'PostgreSQL, a value out of range' => ['ERROR:  value "99999999999" is out of range for type integer', 'ERROR:  value [REDACTED]'];

        yield 'MySQL, a repeated value' => ["Duplicate entry 'o'neil@example.org' for key 'people.email'", "Duplicate entry [REDACTED] for key 'people.email'"];

        yield 'MySQL, a value of the wrong type' => ["Incorrect integer value: 'ana\nmaria' for column 'age' at row 1", "Incorrect integer value: [REDACTED] for column 'age' at row 1"];

        yield 'MySQL, a value with no name after it' => ["Truncated incorrect DOUBLE value: 'ana'", 'Truncated incorrect DOUBLE value: [REDACTED]'];

        yield 'MySQL, the statement' => ["the right syntax to use near 'ana@example.org' at line 1", 'the right syntax to use near [REDACTED] at line 1'];

        yield 'SQLite, the statement' => ['near "ana": syntax error', 'near [REDACTED]: syntax error'];
    }

    #[Test]
    public function aTextWithNoValueIsTheSameException(): void
    {
        $failure = new PDOException('SQLSTATE[23000]: UNIQUE constraint failed: people.email');

        self::assertSame($failure, DriverFailure::withoutValues($failure));
    }
}
