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

use InvalidArgumentException;
use Middag\Framework\Database\SqlIdentifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(SqlIdentifier::class)]
final class SqlIdentifierTest extends TestCase
{
    #[Test]
    #[DataProvider('injectionAttempts')]
    public function columnRejectsAnythingOutsideTheGrammar(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        SqlIdentifier::column($value);
    }

    #[Test]
    #[DataProvider('injectionAttempts')]
    public function selectItemRejectsAnythingOutsideTheGrammar(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        SqlIdentifier::selectItem($value);
    }

    #[Test]
    #[DataProvider('injectionAttempts')]
    public function tableRejectsAnythingOutsideTheGrammar(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        SqlIdentifier::table($value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function injectionAttempts(): iterable
    {
        yield 'statement break' => ['id; DROP TABLE users'];

        yield 'comment' => ['id -- '];

        yield 'block comment' => ['id/**/'];

        yield 'quote' => ["name' OR '1'='1"];

        yield 'double quote' => ['"name"'];

        yield 'backtick' => ['`name`'];

        yield 'parenthesis' => ['(SELECT password FROM users)'];

        yield 'leading digit' => ['1name'];

        yield 'empty' => [''];

        yield 'whitespace padded' => [' id '];

        yield 'trailing newline' => ["id\n"];

        yield 'too many segments' => ['a.b.c.d'];

        yield 'empty segment' => ['users..id'];

        yield 'non-ascii' => ['nóme'];
    }

    #[Test]
    public function acceptsPlainDottedAndAliasedIdentifiers(): void
    {
        self::assertSame('users', SqlIdentifier::table('users'));
        self::assertSame('main.users', SqlIdentifier::table('main.users'));
        self::assertSame('id', SqlIdentifier::column('id'));
        self::assertSame('users.id', SqlIdentifier::column('users.id'));
        self::assertSame('main.users.id', SqlIdentifier::column('main.users.id'));
        self::assertSame('_col2', SqlIdentifier::name('_col2'));
        self::assertSame('u', SqlIdentifier::alias('u'));

        foreach (['*', 'users.*', 'id', 'users.id', 'users.id AS user_id', 'users.id user_id', 'name as label'] as $item) {
            self::assertSame($item, SqlIdentifier::selectItem($item));
        }
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function rejectsTheShapesEachKindDoesNotAllow(): void
    {
        $cases = [
            static fn (): string => SqlIdentifier::table('a.b.c'),
            static fn (): string => SqlIdentifier::table('users u'),
            static fn (): string => SqlIdentifier::name('users.id'),
            static fn (): string => SqlIdentifier::alias('a.b'),
            static fn (): string => SqlIdentifier::selectItem('* AS everything'),
            static fn (): string => SqlIdentifier::selectItem('id AS a b'),
            static fn (): string => SqlIdentifier::selectItem('COUNT(*)'),
            static fn (): string => SqlIdentifier::selectItem('count(*) AS n'),
            static fn (): string => SqlIdentifier::selectItem('SUM(amount) total'),
            static fn (): string => SqlIdentifier::selectItem('COUNT(DISTINCT user_id) AS users'),
            static fn (): string => SqlIdentifier::selectItem('LOWER(name)'),
            static fn (): string => SqlIdentifier::column('COUNT(*)'),
            static fn (): string => SqlIdentifier::column('MAX(score)'),
            static fn (): string => SqlIdentifier::column('users.*'),
            static fn (): string => SqlIdentifier::column('id AS x'),
            static fn (): string => SqlIdentifier::joinOperator('= 1 OR 1 ='),
            static fn (): string => SqlIdentifier::joinOperator('LIKE'),
            static fn (): string => SqlIdentifier::direction('asc; DROP TABLE users'),
            static fn (): string => SqlIdentifier::direction(''),
        ];

        foreach ($cases as $index => $case) {
            try {
                $case();
                self::fail(sprintf('Case %d was accepted.', $index));
            } catch (InvalidArgumentException) {
            }
        }
    }

    #[Test]
    public function joinTargetSplitsTheAlias(): void
    {
        self::assertSame(['posts', null], SqlIdentifier::joinTarget('posts'));
        self::assertSame(['posts', 'p'], SqlIdentifier::joinTarget('posts p'));
        self::assertSame(['main.posts', 'p'], SqlIdentifier::joinTarget('main.posts AS p'));
        self::assertSame(['posts', 'p'], SqlIdentifier::joinTarget('posts as p'));

        $this->expectException(InvalidArgumentException::class);
        SqlIdentifier::joinTarget('posts p ON 1=1 --');
    }

    #[Test]
    public function directionAndJoinOperatorAreClosedSets(): void
    {
        self::assertSame('asc', SqlIdentifier::direction('ASC'));
        self::assertSame('desc', SqlIdentifier::direction('Desc'));

        foreach (['=', '<>', '!=', '<', '<=', '>', '>='] as $operator) {
            self::assertSame($operator, SqlIdentifier::joinOperator($operator));
        }
    }

    #[Test]
    public function theErrorMessageEscapesAndCutsTheRejectedValue(): void
    {
        try {
            SqlIdentifier::column("x\"\n" . str_repeat('a', 100));
            self::fail('Accepted an invalid column.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $message = $invalidArgumentException->getMessage();
            self::assertStringContainsString('column name', $message);
            self::assertStringNotContainsString("\n", $message);
            self::assertStringContainsString('\"', $message);
            self::assertStringContainsString('...', $message);
            self::assertStringNotContainsString(str_repeat('a', 100), $message);
        }
    }
}
