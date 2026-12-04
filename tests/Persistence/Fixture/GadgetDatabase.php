<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence\Fixture;

use Middag\Framework\Database\PdoConnectionAdapter;
use PDO;

/**
 * Test helper: an in-memory SQLite database with `gadgets` and `orders`.
 *
 * @internal
 */
final class GadgetDatabase
{
    public static function create(): PdoConnectionAdapter
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE gadgets (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, tenant INTEGER DEFAULT 1, active INTEGER DEFAULT 1)');
        $pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $pdo->exec("INSERT INTO gadgets (name, tenant, active) VALUES ('a', 1, 1), ('b', 1, 0), ('c', 2, 1), ('d', 2, 1)");

        return new PdoConnectionAdapter($pdo);
    }
}
