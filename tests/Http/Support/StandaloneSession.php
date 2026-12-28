<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Support;

use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\Schema\SchemaAttributeReader;
use Middag\Framework\Database\Schema\SqliteSchemaBuilderAdapter;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\SessionGenerationStoreInterface;
use Middag\Framework\Http\Security\SessionCsrfTokenStorage;
use Middag\Framework\Http\Session\DatabaseSessionGenerationStore;
use PDO;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The standalone session pieces for a test: a Symfony `Session` over the mock
 * array storage, the CSRF storage over it, and the authenticator over both.
 *
 * @internal
 */
final class StandaloneSession
{
    private function __construct() {}

    public static function session(): Session
    {
        return new Session(new MockArraySessionStorage());
    }

    public static function storage(SessionInterface $session): SessionCsrfTokenStorage
    {
        return new SessionCsrfTokenStorage($session);
    }

    public static function authenticator(?SessionInterface $session = null, string $loginPath = '/login', ?SessionGenerationStoreInterface $generations = null, ?ClockInterface $clock = null, int $lifetime = SessionAuthenticator::DEFAULT_LIFETIME): SessionAuthenticator
    {
        $session ??= self::session();

        return new SessionAuthenticator($session, self::storage($session), $loginPath, generations: $generations, clock: $clock, lifetime: $lifetime);
    }

    /**
     * The library's own store over an in-memory SQLite database, with its table.
     */
    public static function generations(): DatabaseSessionGenerationStore
    {
        $connection = new PdoConnectionAdapter(new PDO('sqlite::memory:'));
        (new SqliteSchemaBuilderAdapter($connection))->createTable((new SchemaAttributeReader())->read(DatabaseSessionGenerationStore::class));

        return new DatabaseSessionGenerationStore($connection);
    }
}
