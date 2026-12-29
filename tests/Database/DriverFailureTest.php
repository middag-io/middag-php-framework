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

use Doctrine\DBAL\ConnectionException;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Query;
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
    public function theCauseKeepsTheNamesAndNoValue(string $told, ?string $kept, string $state = '23502'): void
    {
        $failure = new PDOException("SQLSTATE[{$state}]: Not null violation: 7 {$told}");
        $failure->errorInfo = [$state, 7, $told];

        $cause = DriverFailure::withoutValues($failure);

        self::assertSame("SQLSTATE[{$state}]: Not null violation: 7" . ($kept === null ? '' : ' ' . $kept), $cause->getMessage());
        self::assertSame([$state, 7, $kept], $cause->errorInfo);
        self::assertNull($cause->getPrevious());

        // An error of PDO that has no `errorInfo` says it in the message only.
        self::assertSame($cause->getMessage(), DriverFailure::withoutValues(new PDOException($failure->getMessage()))->getMessage());
    }

    /**
     * @return iterable<string, array{0: string, 1: null|string, 2?: string}>
     */
    public static function texts(): iterable
    {
        yield 'PostgreSQL, the whole row' => ["ERROR:  null value in column \"name\" of relation \"people\" violates not-null constraint\nDETAIL:  Failing row contains (1, null, ana@example.org).", 'null value in column "name" of relation "people" violates not-null constraint'];

        yield 'PostgreSQL, a repeated value' => ["ERROR:  duplicate key value violates unique constraint \"people_email_key\"\nDETAIL:  Key (email)=(ana@example.org) already exists.", 'duplicate key value violates unique constraint "people_email_key"'];

        yield 'PostgreSQL, a row with no other' => ["ERROR:  insert or update on table \"fact\" violates foreign key constraint \"fact_person\"\nDETAIL:  Key (person)=(77) is not present.", 'insert or update on table "fact" violates foreign key constraint "fact_person"'];

        yield 'PostgreSQL in another language' => ["ERRO:  valor nulo na coluna \"ana\"\nDETALHE:  Registro que falhou contém (1, null, ana@example.org).", null];

        yield 'PostgreSQL, a value of the wrong type' => ["ERROR:  invalid input syntax for type integer: \"ana\nmaria\"\nLINE 1: SELECT 'ana", null];

        yield 'PostgreSQL, a zone that does not exist' => ['ERROR:  time zone "ana" not recognized', null];

        yield 'PostgreSQL, a value used as a name' => ['ERROR:  column "ana" does not exist', null];

        yield 'PostgreSQL, a value in the place of a name' => ['ERROR:  relation "ana@example.org" does not exist', null];

        yield 'PostgreSQL, a table that does not exist' => ["ERROR:  relation \"people\" does not exist\nLINE 1: SELECT * FROM people WHERE name = 'ana'", 'relation "people" does not exist'];

        yield 'MySQL, a repeated value' => ["Duplicate entry 'o'neil@example.org' for key 'people.email'", "Duplicate entry for key 'people.email'"];

        yield 'MySQL, a value of the wrong type' => ["Incorrect integer value: 'ana\nmaria' for column 'age' at row 1", "Incorrect integer value for column 'age'"];

        yield 'MariaDB, a value of the wrong type' => ["Incorrect integer value: 'ana' for column `app`.`people`.`age` at row 1", "Incorrect integer value for column '`app`.`people`.`age`'"];

        yield 'MySQL, a row with no other' => ['Cannot add or update a child row: a foreign key constraint fails (`app`.`fact`, CONSTRAINT `fact_person` FOREIGN KEY (`person`) REFERENCES `people` (`id`))', 'Cannot add or update a child row: the foreign key constraint fact_person of `app`.`fact` fails'];

        yield 'MySQL, a value with no name after it' => ["Truncated incorrect DOUBLE value: 'ana'", null];

        yield 'MySQL, a value that is no text' => ["Invalid utf8mb4 character string: 'ana'", null];

        yield 'MySQL, a value used as a name' => ["Unknown column 'ana' in 'where clause'", null];

        yield 'MySQL, the statement' => ["You have an error in your SQL syntax; the right syntax to use near 'ana@example.org' at line 1", null];

        yield 'the text of a trigger of PostgreSQL' => ["ERROR:  duplicate key value violates unique constraint \"ana\"\nCONTEXT:  PL/pgSQL function", null, 'P0001'];

        yield 'the text of a trigger of MySQL' => ['ana cannot leave', null, '45000'];

        yield 'SQLite, a repeated value' => ['UNIQUE constraint failed: people.email, people.name', 'UNIQUE constraint failed: people.email, people.name'];

        yield 'SQLite, a condition with a value' => ["CHECK constraint failed: name <> 'ana'", null];

        yield 'SQLite, the statement' => ['near "ana": syntax error', null];
    }

    #[Test]
    public function aTextWithNoValueIsTheSameException(): void
    {
        foreach (['SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: people.email', 'SQLSTATE[HY000]: General error: 5 database is locked', 'There is no active transaction'] as $text) {
            $failure = new PDOException($text);

            self::assertSame($failure, DriverFailure::withoutValues($failure));
        }
    }

    #[Test]
    public function theFailureOfDoctrineKeepsItsClassAndNeitherTheTextNorTheStatement(): void
    {
        $told = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 the row of ana@example.org');
        $told->errorInfo = ['40001', 1213, 'the row of ana@example.org'];
        $failure = new DeadlockException(PdoDriverException::new($told), new Query("UPDATE people SET name = 'ana'", [], []));

        $clean = DriverFailure::ofDoctrine($failure);

        self::assertInstanceOf(DeadlockException::class, $clean);
        self::assertSame('40001', $clean->getSQLState());
        self::assertStringNotContainsString('ana', (string) preg_replace('/ in .*$/m', '', $clean->getMessage() . $clean->getPrevious()?->getMessage() . $clean->getPrevious()?->getPrevious()?->getMessage()));
        self::assertNull($clean->getQuery());

        $own = new ConnectionException('Transaction commit failed because the transaction has been marked for rollback only.');
        self::assertSame($own, DriverFailure::ofDoctrine($own));
    }
}
