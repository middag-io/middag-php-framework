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

use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Auth\SessionUserContextResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Csrf\TokenStorage\SessionTokenStorage;

/**
 * Asking who is acting never opens a session (FW-008, "Who stamps the user
 * context"): with a request stack, the identity is read only from a started
 * session or from the session the main request's cookie names.
 *
 * @internal
 */
#[CoversClass(SessionAuthenticator::class)]
#[CoversClass(SessionUserContextResolver::class)]
final class SessionAuthenticatorNoStartTest extends TestCase
{
    private const array RECORD = ['_sf2_attributes' => ['_middag_auth' => ['id' => 9, 'attributes' => ['role' => 'editor'], 'logged_in_at' => 4_102_444_800]]];

    #[Test]
    public function withNoRequestTheIdentityIsNullAndNoSessionStarts(): void
    {
        [$session, $authenticator] = $this->authenticator(new RequestStack());

        self::assertNull($authenticator->id());
        self::assertNull($authenticator->user());
        self::assertFalse($authenticator->check());
        self::assertNull((new SessionUserContextResolver($authenticator))->getCurrentUserId());
        self::assertFalse($session->isStarted());
    }

    #[Test]
    public function aRequestWithoutTheSessionCookieGetsNullAndNoSessionStarts(): void
    {
        $stack = new RequestStack();
        $stack->push(Request::create('/api/stateless', 'POST'));
        [$session, $authenticator] = $this->authenticator($stack);

        self::assertNull($authenticator->id());
        self::assertNull($authenticator->user());
        self::assertFalse($session->isStarted());
    }

    #[Test]
    public function aRequestWithTheSessionCookieReadsTheIdentity(): void
    {
        $stack = new RequestStack();
        [$session, $authenticator] = $this->authenticator($stack);
        $stack->push(Request::create('/', cookies: [$session->getName() => 'an-id']));

        self::assertSame(9, $authenticator->id());
        self::assertSame(['id' => 9, 'attributes' => ['role' => 'editor']], $authenticator->user());
        self::assertTrue($session->isStarted());
    }

    #[Test]
    public function aSubRequestReadsTheSessionTheMainRequestNames(): void
    {
        $stack = new RequestStack();
        [$session, $authenticator] = $this->authenticator($stack);
        $stack->push(Request::create('/', cookies: [$session->getName() => 'an-id']));
        $stack->push(Request::create('/_fragment'));

        self::assertSame(9, $authenticator->id(), 'a sub-request carries no cookie of its own: the main request names the session');
    }

    #[Test]
    public function aSubRequestWithTheCookieDoesNotNameTheSessionOfAMainRequestWithout(): void
    {
        $stack = new RequestStack();
        [$session, $authenticator] = $this->authenticator($stack);
        $stack->push(Request::create('/api/stateless', 'POST'));
        $stack->push(Request::create('/_fragment', cookies: [$session->getName() => 'an-id']));

        self::assertNull($authenticator->id());
        self::assertFalse($session->isStarted());
    }

    #[Test]
    public function onlyTheCookieOfThisSessionCounts(): void
    {
        $stack = new RequestStack();
        [$session, $authenticator] = $this->authenticator($stack);
        $stack->push(Request::create('/', cookies: ['ANOTHERSESSID' => 'an-id']));

        self::assertNull($authenticator->id());
        self::assertFalse($session->isStarted());
    }

    #[Test]
    public function aStartedSessionIsReadWithNoRequest(): void
    {
        [$session, $authenticator] = $this->authenticator(new RequestStack());
        $session->start();

        self::assertSame(9, $authenticator->id());
    }

    #[Test]
    public function aStorageErrorOfAnExistingSessionPropagates(): void
    {
        $storage = new class extends MockArraySessionStorage {
            public function start(): bool
            {
                throw new RuntimeException('The session store is unreachable.');
            }
        };
        $session = new Session($storage);
        $stack = new RequestStack();
        $stack->push(Request::create('/', cookies: [$session->getName() => 'an-id']));

        $authenticator = new SessionAuthenticator($session, new SessionTokenStorage(new RequestStack()), requestStack: $stack);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The session store is unreachable.');

        $authenticator->id();
    }

    #[Test]
    public function withoutARequestStackTheSessionIsReadAsBefore(): void
    {
        [$session, $authenticator] = $this->authenticator(null);

        self::assertSame(9, $authenticator->id());
        self::assertTrue($session->isStarted());
    }

    /**
     * @return array{Session, SessionAuthenticator}
     */
    private function authenticator(?RequestStack $stack): array
    {
        $storage = new MockArraySessionStorage();
        $storage->setSessionData(self::RECORD);

        $session = new Session($storage);

        return [$session, new SessionAuthenticator($session, new SessionTokenStorage(new RequestStack()), requestStack: $stack)];
    }
}
