<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\OverridingApp\src;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PDO;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The project's database services, each marked so a probe can tell them from
 * the defaults of the composition.
 *
 * @internal
 */
#[Exclude]
final class ProjectDatabase
{
    public const string MARKER_TABLE = 'project_marker';

    public static function connection(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'application_name' => 'project']);
    }

    public static function pdo(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE ' . self::MARKER_TABLE . ' (id INTEGER)');

        return $pdo;
    }
}
