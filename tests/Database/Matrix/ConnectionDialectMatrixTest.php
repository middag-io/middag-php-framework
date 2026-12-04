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

use Middag\Framework\Database\Conformance\ConnectionDialectConformanceTestCase;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The connection and dialect conformance kit against a real server (the
 * db-matrix CI job); skipped without MIDDAG_TEST_DSN.
 *
 * @internal
 */
#[CoversNothing]
final class ConnectionDialectMatrixTest extends ConnectionDialectConformanceTestCase
{
    protected function createConnection(): ConnectionAdapterInterface
    {
        return new PdoConnectionAdapter(MatrixConnection::pdo());
    }
}
