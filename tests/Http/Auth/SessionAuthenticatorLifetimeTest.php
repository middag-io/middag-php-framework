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
use Middag\Framework\Tests\Http\Support\ScriptedGenerationStore;
use Middag\Framework\Tests\Http\Support\StandaloneSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * A session ends at a fixed time after the login, even in use (FW-020), and is
 * then invalidated whole.
 *
 * @internal
 */
#[CoversClass(SessionAuthenticator::class)]
final class SessionAuthenticatorLifetimeTest extends TestCase
{
    #[Test]
    public function theSessionEndsTwelveHoursAfterTheLoginEvenInUse(): void
    {
        $clock = new MockClock('2030-01-01 08:00:00');
        $session = StandaloneSession::session();
        $authenticator = StandaloneSession::authenticator($session, clock: $clock);
        $authenticator->login(7, ['name' => 'Ada']);
        $session->set('cart', ['a']);
        StandaloneSession::storage($session)->setToken('https-middag', 'a-token');
        $before = $session->getId();

        $clock->sleep(43_000);
        self::assertSame(7, $authenticator->id());
        $clock->sleep(199);
        self::assertTrue($authenticator->check());
        self::assertSame(['id' => 7, 'attributes' => ['name' => 'Ada']], $authenticator->user());

        $clock->sleep(1);
        self::assertFalse($authenticator->check());
        self::assertNull($authenticator->user());
        self::assertNull($session->get('cart'), 'the whole session is gone, and not only the identity');
        self::assertFalse(StandaloneSession::storage($session)->hasToken('https-middag'));
        self::assertNotSame($before, $session->getId());
    }

    #[Test]
    public function theApplicationSaysAnotherTime(): void
    {
        $clock = new MockClock();
        $authenticator = StandaloneSession::authenticator(clock: $clock, lifetime: 60);
        $authenticator->login(7);

        $clock->sleep(59);
        self::assertTrue($authenticator->check());
        $clock->sleep(1);
        self::assertFalse($authenticator->check());
    }

    #[Test]
    public function aNewLoginBeginsTheTimeAgain(): void
    {
        $clock = new MockClock();
        $authenticator = StandaloneSession::authenticator(clock: $clock, lifetime: 60);
        $authenticator->login(7);
        $clock->sleep(50);
        $authenticator->login(7);
        $clock->sleep(50);

        self::assertTrue($authenticator->check());
    }

    #[Test]
    public function endingTheOtherSessionsDoesNotMoveTheTimeOfTheOneThatStays(): void
    {
        $clock = new MockClock();
        $authenticator = StandaloneSession::authenticator(generations: new ScriptedGenerationStore(), clock: $clock, lifetime: 60);
        $authenticator->login(7);
        $clock->sleep(50);
        $authenticator->endAllSessions(7, keepCurrent: true);
        self::assertTrue($authenticator->check());

        $clock->sleep(10);
        self::assertFalse($authenticator->check());
    }

    #[Test]
    public function aSessionThatDoesNotSayWhenItBeganIsRefused(): void
    {
        $session = StandaloneSession::session();
        $session->set('_middag_auth', ['id' => 7, 'attributes' => []]);

        self::assertNull(StandaloneSession::authenticator($session)->id());
        self::assertNull($session->get('_middag_auth'));
    }

    #[Test]
    public function aLifetimeThatIsNotPositiveIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        StandaloneSession::authenticator(lifetime: 0);
    }
}
