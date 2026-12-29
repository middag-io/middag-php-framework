<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases;

use InvalidArgumentException;
use PDO;

/**
 * An empty database for one case. SQLite, in a file of the case, unless
 * DATABASE_SERVER names a server: `mysql://root:secret@127.0.0.1:3306` or
 * `pgsql://postgres:secret@127.0.0.1:5432`.
 */
final readonly class DatabaseServer
{
    /**
     * @param array{0: string, 1?: string, 2?: string} $pdo  the arguments of a PDO
     * @param array<string, mixed>                     $dbal the parameters of DBAL
     */
    private function __construct(public string $url, public array $pdo, public array $dbal) {}

    public static function emptyDatabase(string $folder): self
    {
        $server = getenv('DATABASE_SERVER') ?: '';

        if ($server === '') {
            $file = $folder . '/database.sqlite';

            return new self("pdo-sqlite:///{$file}", ["sqlite:{$file}"], ['driver' => 'pdo_sqlite', 'path' => $file]);
        }

        $parts = parse_url($server);

        if (!isset($parts['scheme'], $parts['host'], $parts['port'], $parts['user'], $parts['pass']) || !in_array($parts['scheme'], ['mysql', 'pgsql'], true)) {
            throw new InvalidArgumentException('DATABASE_SERVER is mysql:// or pgsql://, with user, password, host and port.');
        }

        ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'user' => $user, 'pass' => $password] = $parts;
        $name = 'cases_' . bin2hex(random_bytes(6));
        $dsn = "{$scheme}:host={$host};port={$port};dbname=";
        (new PDO($dsn . ($scheme === 'pgsql' ? 'postgres' : 'mysql'), $user, $password))->exec("CREATE DATABASE {$name}");

        return new self(
            "pdo-{$scheme}://{$user}:{$password}@{$host}:{$port}/{$name}",
            [$dsn . $name, $user, $password],
            ['driver' => "pdo_{$scheme}", 'host' => $host, 'port' => $port, 'user' => $user, 'password' => $password, 'dbname' => $name],
        );
    }
}
