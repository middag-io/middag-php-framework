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

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PDO;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\SkippedWithMessageException;

use function getenv;

/**
 * Connection source of the database matrix (the `db-matrix` CI job): a real
 * MySQL, MariaDB or PostgreSQL server named by the environment.
 *
 * `MIDDAG_TEST_DSN` is a PDO DSN (`mysql:host=127.0.0.1;port=3306;dbname=test`,
 * or `pgsql:host=127.0.0.1;dbname=test`), `MIDDAG_TEST_USER` and
 * `MIDDAG_TEST_PASSWORD` its credentials. SQLite is not a matrix engine: the
 * PDO and DBAL connections opened here are separate, so `sqlite::memory:` would
 * give each its own empty database. Without a DSN every matrix test skips
 * cleanly, so a plain `composer test` is unaffected.
 *
 * @internal
 */
final class MatrixConnection
{
    private function __construct() {}

    public static function dsn(): ?string
    {
        $dsn = getenv('MIDDAG_TEST_DSN');

        return is_string($dsn) && $dsn !== '' ? $dsn : null;
    }

    /**
     * @throws SkippedWithMessageException when no DSN is configured
     */
    public static function requireDsn(): string
    {
        $dsn = self::dsn();

        if ($dsn === null) {
            Assert::markTestSkipped('MIDDAG_TEST_DSN is not set; the database matrix runs in the db-matrix CI job.');
        }

        return $dsn;
    }

    public static function driver(): string
    {
        return explode(':', self::requireDsn(), 2)[0];
    }

    public static function pdo(): PDO
    {
        $user = getenv('MIDDAG_TEST_USER');
        $password = getenv('MIDDAG_TEST_PASSWORD');

        return new PDO(
            self::requireDsn(),
            is_string($user) && $user !== '' ? $user : null,
            is_string($password) ? $password : null,
        );
    }

    public static function dbal(): Connection
    {
        $dsn = self::requireDsn();
        $driver = self::driver();

        // pdo() and dbal() open separate connections, so an in-memory SQLite
        // database is two different databases here: tests that use both sides
        // cannot run on it, and the matrix does not target SQLite.
        if ($driver === 'sqlite') {
            return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        }

        $options = [];
        foreach (explode(';', explode(':', $dsn, 2)[1]) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $options[$key] = $value;
        }

        $user = getenv('MIDDAG_TEST_USER');
        $password = getenv('MIDDAG_TEST_PASSWORD');

        return DriverManager::getConnection(array_filter([
            'driver' => 'pdo_' . $driver,
            'host' => $options['host'] ?? null,
            'port' => isset($options['port']) ? (int) $options['port'] : null,
            'dbname' => $options['dbname'] ?? null,
            'user' => is_string($user) && $user !== '' ? $user : null,
            'password' => is_string($password) ? $password : null,
        ], static fn (mixed $v): bool => $v !== null));
    }
}
