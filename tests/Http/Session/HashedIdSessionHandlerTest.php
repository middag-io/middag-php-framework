<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Session;

use Middag\Framework\Http\Session\HashedIdSessionHandler;
use Middag\Framework\Http\Session\RequestAwareNativeSessionStorage;
use Middag\Framework\Tests\Http\Session\Support\BuiltInServer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The server keeps the hash of the session id, and never the id: over real
 * HTTP, with the records that PHP writes.
 *
 * @internal
 */
#[CoversClass(HashedIdSessionHandler::class)]
#[CoversClass(RequestAwareNativeSessionStorage::class)]
final class HashedIdSessionHandlerTest extends TestCase
{
    private BuiltInServer $server;

    protected function setUp(): void
    {
        $this->server = new BuiltInServer();

        if (!$this->server->start([], __DIR__ . '/Support/early_session_router.php')) {
            $this->markTestSkipped('proc_open is not available, so no web server can be started.');
        }
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    #[Test]
    public function theRecordIsUnderTheHashAndTheSessionGoesOnWorking(): void
    {
        $id = $this->login();

        self::assertSame([hash('sha256', $id)], $this->server->records());
        self::assertSame('7', $this->me($id));
        self::assertSame('7', $this->me($id), 'the record is saved again under the same name');
        self::assertSame([hash('sha256', $id)], $this->server->records());
    }

    #[Test]
    public function whoReadsTheNameOfARecordOpensNothingWithIt(): void
    {
        $this->login();
        [$name] = $this->server->records();

        self::assertSame('nobody', $this->me($name));
    }

    #[Test]
    public function aValueChosenBySomebodyElseOpensNothing(): void
    {
        $chosen = str_repeat('a', 32);
        $id = $this->login($chosen);

        self::assertNotSame($chosen, $id);
        self::assertSame('nobody', $this->me($chosen));
        self::assertSame('7', $this->me($id));
    }

    #[Test]
    public function aNewLoginAndTheLogoutEraseTheRecord(): void
    {
        $first = $this->login();
        $second = $this->login($first);

        self::assertNotSame($first, $second);
        self::assertNotContains(hash('sha256', $first), $this->server->records());
        self::assertSame('nobody', $this->me($first));
        self::assertSame('7', $this->me($second));

        $this->server->get('/logout', ['Cookie: PHPSESSID=' . $second]);

        self::assertNotContains(hash('sha256', $second), $this->server->records());
        self::assertSame('nobody', $this->me($second));
    }

    private function login(?string $cookie = null): string
    {
        $line = BuiltInServer::sessionCookie($this->server->get('/login', null === $cookie ? [] : ['Cookie: PHPSESSID=' . $cookie]));
        self::assertSame(1, preg_match('/PHPSESSID=([^;]+)/', $line, $matches));

        return $matches[1];
    }

    private function me(string $id): string
    {
        return $this->server->get('/me', ['Cookie: PHPSESSID=' . $id])['body'];
    }
}
