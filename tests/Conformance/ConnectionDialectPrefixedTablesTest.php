<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Database\Conformance\ConnectionDialectConformanceTestCase;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\PrefixingSqlDialect;
use Middag\Framework\Database\StandardSqlDialect;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The connection and dialect conformance kit run against a dialect whose
 * physical table name differs from the logical one, as a Moodle (`{name}`) or
 * a WordPress (`wp_name`) dialect does. A kit clause that hands the physical
 * name to the query builder maps it twice and fails here.
 *
 * @internal
 */
#[CoversNothing]
final class ConnectionDialectPrefixedTablesTest extends ConnectionDialectConformanceTestCase
{
    protected function createConnection(): ConnectionAdapterInterface
    {
        return new PdoConnectionAdapter(new PDO('sqlite::memory:'), new PrefixingSqlDialect(new StandardSqlDialect(), 'kit_'));
    }
}
