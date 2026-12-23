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

use Doctrine\DBAL\DriverManager;
use Middag\Framework\Database\Conformance\ConnectionDialectConformanceTestCase;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Internal\DbalTransactionConnectionAdapter;

/**
 * The connection and dialect conformance kit run against the connection of the
 * standalone composition, over in-memory SQLite.
 *
 * @internal
 */
final class ConnectionDialectStandaloneTest extends ConnectionDialectConformanceTestCase
{
    protected function createConnection(): ConnectionAdapterInterface
    {
        return new DbalTransactionConnectionAdapter(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
    }
}
