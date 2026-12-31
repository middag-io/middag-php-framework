<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database\Matrix;

use Middag\Framework\Database\Conformance\SchemaIndexConformanceTestCase;
use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter;
use Middag\Framework\Database\Schema\MysqlSchemaBuilderAdapter;

/**
 * The kit of the indexes over a real server: the MySQL adapter in MySQL and MariaDB,
 * and the DBAL one in PostgreSQL. Skipped without MIDDAG_TEST_DSN.
 *
 * @internal
 */
final class SchemaIndexMatrixTest extends SchemaIndexConformanceTestCase
{
    protected function createAdapter(): SchemaBuilderAdapterInterface
    {
        return MatrixConnection::driver() === 'pgsql'
            ? new DbalSchemaBuilderAdapter(MatrixConnection::dbal())
            : new MysqlSchemaBuilderAdapter(new PdoConnectionAdapter(MatrixConnection::pdo()));
    }
}
