<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Tests\Database\Matrix\BrokenConstraintCases;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Only a repeated key is a duplicate, on SQLite.
 *
 * @internal
 */
#[CoversClass(PdoConnectionAdapter::class)]
final class BrokenConstraintTest extends TestCase
{
    use BrokenConstraintCases;

    private function connection(): ConnectionAdapterInterface
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('PRAGMA foreign_keys = ON');

        return new PdoConnectionAdapter($pdo);
    }
}
