<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Database\Conformance\ConnectionDialectConformanceTestCase;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\StandardSqlDialect;
use PDO;

/**
 * A host connection that over-claims its capabilities, and calls every broken
 * constraint a repeated key.
 *
 * @internal
 */
final class ConnectionDialectViolation extends ConnectionDialectConformanceTestCase implements ViolatesTheKit
{
    public static function brokenClauses(): array
    {
        return ['theDialectBuildsRowLocksThatRunInATransaction', 'transactionNeverReportsAsSavedWhatAFailedStatementUndid', 'aMissingRequiredValueIsNotARepeatedKey'];
    }

    protected function createConnection(): ConnectionAdapterInterface
    {
        return new OverClaimingConnection(new PdoConnectionAdapter(new PDO('sqlite::memory:'), new StandardSqlDialect()));
    }
}
