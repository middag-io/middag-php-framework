<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database\Matrix;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Middag\Framework\Database\Internal\FailureReportingMiddleware;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * A commit of Doctrine that answers as done has saved, also after a failure that
 * the work caught.
 *
 * @internal
 */
final class DoctrineCommitMatrixTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $params = MatrixConnection::dbal()->getParams();
        $this->connection = DriverManager::getConnection($params, (new Configuration())->setMiddlewares([new FailureReportingMiddleware()]));
        $this->connection->executeStatement('DROP TABLE IF EXISTS middag_matrix_commit');
        $this->connection->executeStatement('CREATE TABLE middag_matrix_commit (id INT PRIMARY KEY)');
    }

    protected function tearDown(): void
    {
        if (MatrixConnection::dsn() !== null) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS middag_matrix_commit');
            $this->connection->close();
        }
    }

    #[Test]
    public function transactionalEitherSavesOrFails(): void
    {
        $failed = null;

        try {
            $this->connection->transactional(static function (Connection $connection): void {
                $connection->executeStatement('INSERT INTO middag_matrix_commit VALUES (1)');

                try {
                    $connection->executeStatement('INSERT INTO middag_matrix_commit VALUES (1)');
                } catch (Throwable) {
                }
            });
        } catch (Throwable $thrown) {
            $failed = $thrown;
        }

        $saved = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM middag_matrix_commit');
        // PostgreSQL saves nothing and says so; the others keep the first row.
        self::assertSame(MatrixConnection::driver() === 'pgsql' ? [0, true] : [1, false], [$saved, $failed instanceof Throwable], (string) $failed?->getMessage());
        self::assertStringNotContainsString('no active transaction', (string) $failed?->getMessage());
        self::assertSame(0, $this->connection->getTransactionNestingLevel());
    }
}
