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

use Middag\Framework\Database\Conformance\VersionTrackerConformanceTestCase;
use Middag\Framework\Database\Contract\VersionTrackerInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\Schema\MysqlVersionTracker;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The version tracker kit run against the standalone default,
 * {@see MysqlVersionTracker}, over in-memory SQLite.
 *
 * @internal
 */
#[CoversNothing]
final class VersionTrackerDefaultsTest extends VersionTrackerConformanceTestCase
{
    private ?PdoConnectionAdapter $connection = null;

    protected function createTracker(): VersionTrackerInterface
    {
        $this->connection ??= new PdoConnectionAdapter(new PDO('sqlite::memory:'));

        return new MysqlVersionTracker($this->connection, 'kit');
    }
}
