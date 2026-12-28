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
use LogicException;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\SessionGenerationStoreInterface;
use Middag\Framework\Tests\Http\Support\ScriptedGenerationStore;
use Middag\Framework\Tests\Http\Support\StandaloneSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;

/**
 * Ending every session of a person (FW-020): the login copies the number of
 * the person into the session, and a session with another number is refused
 * and invalidated whole.
 *
 * @internal
 */
#[CoversClass(SessionAuthenticator::class)]
final class SessionAuthenticatorEndSessionsTest extends TestCase
{
    private const string KEY = '_middag_auth';

    #[Test]
    public function withoutAStoreEndingThrowsAndNamesWhatToBind(): void
    {
        $authenticator = StandaloneSession::authenticator();
        $authenticator->login(7);

        try {
            $authenticator->endAllSessions(7);
            self::fail('without a store the sessions cannot be ended');
        } catch (LogicException $logicException) {
            self::assertStringContainsString(SessionGenerationStoreInterface::class, $logicException->getMessage());
        }

        self::assertSame(7, $authenticator->id());
        self::assertSame(['id' => 7, 'attributes' => []], $authenticator->user());
    }

    #[Test]
    public function anEmptyIdIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        StandaloneSession::authenticator(generations: new ScriptedGenerationStore())->endAllSessions('');
    }

    /**
     * @param callable(SessionAuthenticator): mixed $ask
     */
    #[Test]
    #[DataProvider('questions')]
    public function anEndedSessionIsInvalidatedWholeByWhicheverQuestionComesFirst(callable $ask): void
    {
        $store = new ScriptedGenerationStore();
        $session = StandaloneSession::session();
        $authenticator = StandaloneSession::authenticator($session, generations: $store);
        $authenticator->login(7, ['name' => 'Ada']);
        $session->set('cart', ['a']);
        StandaloneSession::storage($session)->setToken('https-middag', 'a-token');
        $before = $session->getId();

        $store->advance(7);

        self::assertEmpty($ask($authenticator));
        self::assertNull($session->get('cart'));
        self::assertNull($session->get(self::KEY));
        self::assertFalse(StandaloneSession::storage($session)->hasToken('https-middag'));
        self::assertNotSame($before, $session->getId());
    }

    /**
     * @return iterable<string, array{callable(SessionAuthenticator): mixed}>
     */
    public static function questions(): iterable
    {
        yield 'user()' => [static fn (SessionAuthenticator $authenticator): ?array => $authenticator->user()];

        yield 'id()' => [static fn (SessionAuthenticator $authenticator): int|string|null => $authenticator->id()];

        yield 'check()' => [static fn (SessionAuthenticator $authenticator): bool => $authenticator->check()];
    }

    #[Test]
    public function aSessionWithNoNumberWorksUntilTheFirstEnding(): void
    {
        $store = new ScriptedGenerationStore();
        $session = StandaloneSession::session();
        // The record of a login made with no store bound.
        StandaloneSession::authenticator($session)->login(7);
        self::assertSame(['id' => 7, 'attributes' => []], $session->get(self::KEY));

        $authenticator = StandaloneSession::authenticator($session, generations: $store);
        self::assertSame(7, $authenticator->id());

        $store->advance(7);
        self::assertNull($authenticator->id());
    }

    #[Test]
    public function aSessionWithNoNumberCanBeTheOneThatStays(): void
    {
        $session = StandaloneSession::session();
        StandaloneSession::authenticator($session)->login(7);
        $authenticator = StandaloneSession::authenticator($session, generations: new ScriptedGenerationStore());

        $authenticator->endAllSessions(7, true);

        self::assertSame(7, $authenticator->id());
    }

    #[Test]
    public function theNumberIsReadOnceInEachRequest(): void
    {
        $store = new ScriptedGenerationStore();
        $stack = new RequestStack();
        $session = StandaloneSession::session();
        $authenticator = $this->authenticator($session, $store, $stack);

        $stack->push($this->request($session));
        $authenticator->login(7);
        $authenticator->id();
        self::assertSame(1, $store->reads);
        $stack->pop();

        $stack->push($this->request($session));
        self::assertTrue($authenticator->check());
        self::assertSame(7, $authenticator->id());
        self::assertNotNull($authenticator->user());
        $stack->push(Request::create('/_fragment'));
        self::assertSame(7, $authenticator->id());
        self::assertSame(2, $store->reads, 'one more read for the second request, its sub-request included');
        $stack->pop();
        $stack->pop();

        $store->advance(7);
        $stack->push($this->request($session));
        self::assertFalse($authenticator->check(), 'the next request reads the number again');
        self::assertSame(3, $store->reads);
    }

    #[Test]
    public function theSessionThatStaysHoldsTheNumberOfItsOwnCall(): void
    {
        $store = new ScriptedGenerationStore();
        $session = StandaloneSession::session();
        $authenticator = StandaloneSession::authenticator($session, generations: $store);
        $authenticator->login(7);

        // Another call ends everything right after this one advanced.
        $store->afterAdvance = static function (ScriptedGenerationStore $store): void {
            $store->afterAdvance = null;
            $store->advance(7);
        };
        $authenticator->endAllSessions(7, true);

        self::assertSame(1, $session->get(self::KEY)['generation']);
        self::assertNull($authenticator->id(), 'the later call ended this session too');
    }

    #[Test]
    public function aSessionThatWasAlreadyEndedDoesNotStay(): void
    {
        $store = new ScriptedGenerationStore();
        $stack = new RequestStack();
        $session = StandaloneSession::session();
        $authenticator = $this->authenticator($session, $store, $stack);
        $stack->push($this->request($session));
        $authenticator->login(7);

        $store->advance(7);
        $authenticator->endAllSessions(7, true);

        self::assertNull($authenticator->id());
        self::assertNull($session->get(self::KEY));
    }

    #[Test]
    public function endingInTheRequestIsSeenByTheSameRequest(): void
    {
        $stack = new RequestStack();
        $session = StandaloneSession::session();
        $authenticator = $this->authenticator($session, new ScriptedGenerationStore(), $stack);
        $stack->push($this->request($session));
        $authenticator->login(7);
        $session->set('cart', ['a']);

        $authenticator->endAllSessions(7, true);
        self::assertSame(7, $authenticator->id());
        self::assertSame(['a'], $session->get('cart'), 'the session that stays keeps its data');

        $authenticator->endAllSessions(7);
        self::assertNull($authenticator->id());
        self::assertNull($session->get('cart'));

        $authenticator->login(7);
        self::assertSame(7, $authenticator->id(), 'a login after the ending opens a session that is accepted');
    }

    #[Test]
    public function anIntegerAndTheSameNumberAsAStringAreOnePerson(): void
    {
        $session = StandaloneSession::session();
        $authenticator = StandaloneSession::authenticator($session, generations: StandaloneSession::generations());
        $authenticator->login(7);

        $authenticator->endAllSessions('7', true);
        self::assertSame(7, $authenticator->id());

        $authenticator->endAllSessions('7');
        self::assertNull($authenticator->id());
    }

    #[Test]
    public function endingWithNoRequestStartsNoSession(): void
    {
        $store = new ScriptedGenerationStore();
        $session = StandaloneSession::session();

        $this->authenticator($session, $store, new RequestStack())->endAllSessions(7, true);

        self::assertSame(1, $store->current(7));
        self::assertFalse($session->isStarted());
    }

    #[Test]
    public function theNumberIsNotPartOfTheUser(): void
    {
        $authenticator = StandaloneSession::authenticator(generations: new ScriptedGenerationStore());
        $authenticator->login(7, ['name' => 'Ada']);

        self::assertSame(['id' => 7, 'attributes' => ['name' => 'Ada']], $authenticator->user());
    }

    #[Test]
    public function aStoreThatFailsLetsNobodyInAndALoginWritesNothing(): void
    {
        $store = new ScriptedGenerationStore();
        $session = StandaloneSession::session();
        $authenticator = StandaloneSession::authenticator($session, generations: $store);
        $authenticator->login(7);
        $store->failure = new RuntimeException('The store is unreachable.');

        foreach ([$authenticator->id(...), $authenticator->user(...), $authenticator->check(...), static fn () => $authenticator->login(8)] as $call) {
            try {
                $call();
                self::fail('the error of the store must propagate');
            } catch (RuntimeException $runtimeException) {
                self::assertSame('The store is unreachable.', $runtimeException->getMessage());
            }
        }

        $store->failure = null;
        self::assertSame(7, $authenticator->id());
    }

    private function authenticator(Session $session, SessionGenerationStoreInterface $store, RequestStack $stack): SessionAuthenticator
    {
        return new SessionAuthenticator($session, StandaloneSession::storage($session), requestStack: $stack, generations: $store);
    }

    private function request(Session $session): Request
    {
        return Request::create('/', cookies: [$session->getName() => 'an-id']);
    }
}
