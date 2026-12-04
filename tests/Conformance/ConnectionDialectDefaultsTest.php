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
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The connection and dialect conformance kit run against the standalone
 * default: {@see PdoConnectionAdapter} over in-memory SQLite.
 *
 * @internal
 */
#[CoversNothing]
final class ConnectionDialectDefaultsTest extends ConnectionDialectConformanceTestCase
{
    protected function createConnection(): ConnectionAdapterInterface
    {
        return new PdoConnectionAdapter(new PDO('sqlite::memory:'));
    }
}
