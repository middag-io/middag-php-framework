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

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Only a repeated key is a duplicate, on a real server (the db-matrix CI job);
 * skipped without MIDDAG_TEST_DSN.
 *
 * @internal
 */
#[CoversClass(PdoConnectionAdapter::class)]
final class BrokenConstraintMatrixTest extends TestCase
{
    use BrokenConstraintCases;

    protected function tearDown(): void
    {
        if (MatrixConnection::dsn() !== null) {
            $this->dropConstraintTables($this->connection());
        }
    }

    private function connection(): ConnectionAdapterInterface
    {
        return new PdoConnectionAdapter(MatrixConnection::pdo());
    }
}
