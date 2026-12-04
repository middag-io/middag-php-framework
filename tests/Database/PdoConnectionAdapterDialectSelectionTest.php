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

use Middag\Framework\Database\MysqlSqlDialect;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\PostgresSqlDialect;
use Middag\Framework\Database\StandardSqlDialect;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FW-017 dialect selection: an explicit dialect wins; otherwise the dialect
 * follows PDO::ATTR_DRIVER_NAME. The driver name is faked by a PDO that never
 * opens a connection, so no MySQL or PostgreSQL server is needed here (the
 * real-server runs live in the db-matrix CI job).
 *
 * @internal
 */
#[CoversClass(PdoConnectionAdapter::class)]
final class PdoConnectionAdapterDialectSelectionTest extends TestCase
{
    /**
     * @param class-string $expected
     */
    #[Test]
    #[DataProvider('drivers')]
    public function theDialectFollowsThePdoDriverName(string $driver, string $expected): void
    {
        self::assertInstanceOf($expected, (new PdoConnectionAdapter($this->fakePdo($driver)))->dialect());
    }

    #[Test]
    #[DataProvider('drivers')]
    public function anExplicitDialectWinsOverTheDriver(string $driver): void
    {
        $explicit = new StandardSqlDialect();
        $adapter = new PdoConnectionAdapter($this->fakePdo($driver), $explicit);

        self::assertSame($explicit, $adapter->dialect());
    }

    /**
     * @return iterable<string, array{string, class-string}>
     */
    public static function drivers(): iterable
    {
        yield 'mysql (MySQL and MariaDB)' => ['mysql', MysqlSqlDialect::class];

        yield 'pgsql' => ['pgsql', PostgresSqlDialect::class];

        yield 'sqlite' => ['sqlite', StandardSqlDialect::class];

        yield 'any other driver' => ['sqlsrv', StandardSqlDialect::class];
    }

    #[Test]
    public function aRealSqliteConnectionSelectsTheStandardDialect(): void
    {
        $adapter = new PdoConnectionAdapter(new PDO('sqlite::memory:'));

        self::assertInstanceOf(StandardSqlDialect::class, $adapter->dialect());
    }

    private function fakePdo(string $driver): PDO
    {
        return new class($driver) extends PDO {
            public function __construct(private readonly string $driver) {}

            public function getAttribute(int $attribute): mixed
            {
                return $attribute === PDO::ATTR_DRIVER_NAME ? $this->driver : null;
            }

            public function setAttribute(int $attribute, mixed $value): bool
            {
                return true;
            }
        };
    }
}
