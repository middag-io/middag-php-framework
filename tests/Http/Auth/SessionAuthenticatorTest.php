<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Auth;

use InvalidArgumentException;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Security\SessionCsrfTokenStorage;
use Middag\Framework\Http\Session\SessionRegenerationFailedException;
use Middag\Framework\Tests\Http\Support\StandaloneSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * @internal
 */
#[CoversClass(SessionAuthenticator::class)]
final class SessionAuthenticatorTest extends TestCase
{
    #[Test]
    public function startsUnauthenticated(): void
    {
        $auth = StandaloneSession::authenticator();

        $this->assertFalse($auth->check());
        $this->assertNull($auth->id());
        $this->assertNull($auth->user());
    }

    #[Test]
    public function anEmptyUserIdIsRefusedAndNothingIsSaved(): void
    {
        $auth = StandaloneSession::authenticator();

        try {
            $auth->login('');
            self::fail('an empty id must be refused');
        } catch (InvalidArgumentException) {
            self::assertFalse($auth->check());
            self::assertNull($auth->user());
        }
    }

    #[Test]
    public function loginEstablishesIdentityAndAttributes(): void
    {
        $auth = StandaloneSession::authenticator();
        $auth->login(7, ['name' => 'Grace', 'email' => 'grace@example.test']);

        $this->assertTrue($auth->check());
        $this->assertSame(7, $auth->id());
        $this->assertSame(
            ['id' => 7, 'attributes' => ['name' => 'Grace', 'email' => 'grace@example.test']],
            $auth->user(),
        );
    }

    #[Test]
    public function aUuidIdentityIsKeptAsAString(): void
    {
        $uuid = '0190d5b4-7a33-7c2e-9f3e-5b7d2c1a8e44';
        $auth = StandaloneSession::authenticator();
        $auth->login($uuid);

        $this->assertTrue($auth->check());
        $this->assertSame($uuid, $auth->id());

        $auth->login('42');
        $this->assertSame('42', $auth->id());
    }

    #[Test]
    public function logoutClearsIdentity(): void
    {
        $auth = StandaloneSession::authenticator();
        $auth->login(7);
        $auth->logout();

        $this->assertFalse($auth->check());
        $this->assertNull($auth->id());
    }

    #[Test]
    public function identityPersistsAcrossAuthenticatorInstancesSharingTheSession(): void
    {
        $session = StandaloneSession::session();
        StandaloneSession::authenticator($session)->login(99);

        $this->assertSame(99, StandaloneSession::authenticator($session)->id());
    }

    #[Test]
    public function exposesConfiguredLoginPath(): void
    {
        $this->assertSame('/login', StandaloneSession::authenticator()->loginPath());
        $this->assertSame('/auth/sign-in', StandaloneSession::authenticator(loginPath: '/auth/sign-in')->loginPath());
    }

    #[Test]
    public function loginMigratesTheSessionBeforePersistingTheIdentityAndThenClearsTheTokens(): void
    {
        $session = StandaloneSession::session();
        $session->start();

        $before = $session->getId();
        $session->set('anonymous', 'value');
        $storage = $this->recordingStorage($session);

        (new SessionAuthenticator($session, $storage))->login(42, ['role' => 'admin']);

        // The id changed before the tokens were cleared, and the identity is
        // written after both: an id fixed by an attacker before the login does
        // not carry into the authenticated session.
        $this->assertNotSame($before, $session->getId());
        $this->assertSame([$session->getId()], $storage->clearedUnderId);
        $this->assertSame(42, StandaloneSession::authenticator($session)->id());
    }

    #[Test]
    public function logoutInvalidatesTheWholeSessionAndClearsTheTokens(): void
    {
        $session = StandaloneSession::session();
        $storage = new SessionCsrfTokenStorage($session);
        $auth = new SessionAuthenticator($session, $storage);
        $auth->login(7);
        $session->getFlashBag()->add('success', 'Saved');
        $session->set('other', 'value');
        $storage->setToken('middag', 'stored-token');

        $auth->logout();

        $this->assertFalse($auth->check());
        $this->assertSame([], $session->all(), 'not only the identity: every value is gone');
        $this->assertFalse($storage->hasToken('middag'));
        $this->assertSame([], $session->getFlashBag()->peekAll());
    }

    #[Test]
    public function logoutMovesTheSessionToAFreshIdBeforeClearingTheTokens(): void
    {
        $session = StandaloneSession::session();
        $storage = $this->recordingStorage($session);
        $auth = new SessionAuthenticator($session, $storage);
        $auth->login(42);

        $storage->clearedUnderId = [];
        $before = $session->getId();

        $auth->logout();

        $this->assertNotSame($before, $session->getId());
        $this->assertSame([$session->getId()], $storage->clearedUnderId);
        $this->assertNull($auth->id());
    }

    #[Test]
    public function aFailedMigrationAbortsTheLoginAndWritesNoIdentity(): void
    {
        $storage = new class extends MockArraySessionStorage {
            public function regenerate(bool $destroy = false, ?int $lifetime = null): bool
            {
                return false;
            }
        };
        $session = new Session($storage);
        $auth = StandaloneSession::authenticator($session);

        try {
            $auth->login(7);
            self::fail('a login on a session whose id cannot change must abort');
        } catch (SessionRegenerationFailedException) {
            self::assertFalse($auth->check());
            self::assertNull($session->get('_middag_auth'));
        }
    }

    #[Test]
    public function aFailedInvalidationDoesNotReportALogout(): void
    {
        $storage = new class extends MockArraySessionStorage {
            public function regenerate(bool $destroy = false, ?int $lifetime = null): bool
            {
                return false;
            }
        };
        $auth = StandaloneSession::authenticator(new Session($storage));

        $this->expectException(SessionRegenerationFailedException::class);
        $auth->logout();
    }

    /**
     * A token storage that records the session id at the moment it is cleared.
     */
    private function recordingStorage(Session $session): ClearableTokenStorageInterface
    {
        return new class($session) implements ClearableTokenStorageInterface {
            /** @var list<string> */
            public array $clearedUnderId = [];

            public function __construct(private readonly Session $session) {}

            public function getToken(string $tokenId): string
            {
                return '';
            }

            public function setToken(string $tokenId, string $token): void {}

            public function removeToken(string $tokenId): ?string
            {
                return null;
            }

            public function hasToken(string $tokenId): bool
            {
                return false;
            }

            public function clear(): void
            {
                $this->clearedUnderId[] = $this->session->getId();
            }
        };
    }
}
