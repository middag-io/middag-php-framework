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

use Middag\Framework\Bus\Context\Impersonation;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Bus\Middleware\UserContextFrame;
use Middag\Framework\Http\Auth\ActingUser;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Auth\SessionUserContextResolver;
use Middag\Framework\Logging\LogTrace;
use Middag\Framework\Observability\RequestId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Csrf\TokenStorage\SessionTokenStorage;

/**
 * @internal
 */
#[CoversClass(ActingUser::class)]
#[CoversClass(LogTrace::class)]
#[CoversClass(SessionAuthenticator::class)]
final class ActingUserTest extends TestCase
{
    #[Test]
    public function whoActsAsAnotherPersonIsSaidWithTheTwoIds(): void
    {
        $trace = $this->trace($this->resolver(7, new Impersonation(2, ['course' => 3])));

        self::assertSame(['actorId' => 2, 'onBehalfOfId' => 7], $this->who($trace));
        self::assertSame(['actorId' => 7], $this->who($this->trace($this->resolver(7))));
        self::assertSame([], $this->who($this->trace($this->resolver(null))));
    }

    #[Test]
    public function theWorkOfAMessageHasTheTwoIdsOfWhoSentIt(): void
    {
        $frame = new UserContextFrame();
        $acting = new ActingUser(fn (): UserContextResolverInterface => $this->resolver(9), frame: $frame);
        $trace = $this->trace($acting);

        $frame->open(new UserContextStamp(7, new Impersonation(2)));
        self::assertSame(['actorId' => 2, 'onBehalfOfId' => 7], $this->who($trace));

        $frame->open(null);
        self::assertSame([], $this->who($trace), 'work of the system, sent from inside the work of a person');

        $frame->close();
        $frame->close();
        self::assertSame(['actorId' => 9], $this->who($trace));
    }

    /**
     * @param array<string, int|string> $expected
     */
    #[Test]
    #[DataProvider('ids')]
    public function onlyWhatLooksLikeAnIdIsWritten(int|string $id, array $expected): void
    {
        self::assertSame($expected, $this->who($this->trace($this->resolver($id))));
    }

    /**
     * @return iterable<string, array{int|string, array<string, int|string>}>
     */
    public static function ids(): iterable
    {
        yield 'a number' => [42, ['actorId' => 42]];

        yield 'a UUID' => ['0198f3b2-7c1d-7e55-9a1b-3f4f5a6b7c8d', ['actorId' => '0198f3b2-7c1d-7e55-9a1b-3f4f5a6b7c8d']];

        yield 'an e-mail' => ['ana@example.org', []];

        yield 'a name' => ['Ana Souza', []];

        yield 'a second line' => ["42\n", []];
    }

    #[Test]
    public function aResolverThatFailsCostsOnlyTheIds(): void
    {
        $trace = $this->trace(static fn (): never => throw new RuntimeException('the database is off'));

        self::assertSame(['requestId' => null, 'version' => 'unknown', 'environment' => 'unknown', 'event' => 'order_created'], $trace->of('order_created'));
    }

    #[Test]
    public function aResolverThatWritesToTheLogMakesNoCircle(): void
    {
        $asked = 0;
        $inside = [];
        $trace = null;
        $trace = $this->trace(function () use (&$trace, &$asked, &$inside): UserContextResolverInterface {
            ++$asked;
            self::assertInstanceOf(LogTrace::class, $trace);
            $inside = $this->who($trace);

            return $this->resolver(7);
        });

        self::assertSame(['actorId' => 7], $this->who($trace));
        self::assertSame(1, $asked);
        self::assertSame([], $inside);
        self::assertSame(['actorId' => 7], $this->who($trace), 'and the next line asks again');
    }

    #[Test]
    public function aSessionThatIsOverIsNotEndedByALine(): void
    {
        $clock = new MockClock('2026-01-05 08:00:00');
        $session = new Session(new MockArraySessionStorage());
        $request = Request::create('/', cookies: [$session->getName() => 'x']);
        $request->setSession($session);
        $stack = new RequestStack();
        $stack->push($request);
        $authenticator = new SessionAuthenticator($session, new SessionTokenStorage($stack), requestStack: $stack, clock: $clock, lifetime: 60);
        $acting = new ActingUser(
            static fn (): SessionUserContextResolver => new SessionUserContextResolver($authenticator),
            hostSession: false,
            requestStack: $stack,
            authenticator: static fn (): SessionAuthenticator => $authenticator,
        );

        self::assertNull($acting->getCurrentUserId());
        self::assertFalse($session->isStarted());

        $authenticator->login(7);
        self::assertSame(7, $acting->getCurrentUserId());

        $session->set('cart', 'c-1');
        $id = $session->getId();
        $clock->sleep(60);

        self::assertNull($acting->getCurrentUserId());
        self::assertSame([$id, 'c-1'], [$session->getId(), $session->get('cart')]);

        self::assertNull($authenticator->id());
        self::assertNull($session->get('cart'), 'the reading of the application ends it');
    }

    #[Test]
    public function aLineAfterALogoutDoesNotOpenTheSessionAgain(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $request = Request::create('/', cookies: [$session->getName() => 'x']);
        $request->setSession($session);
        $stack = new RequestStack();
        $stack->push($request);
        $authenticator = new SessionAuthenticator($session, new SessionTokenStorage($stack), requestStack: $stack);
        $acting = new ActingUser(
            static fn (): SessionUserContextResolver => new SessionUserContextResolver($authenticator),
            hostSession: false,
            requestStack: $stack,
            authenticator: static fn (): SessionAuthenticator => $authenticator,
        );
        $authenticator->login(7);
        $acting->accept(new ControllerEvent($this->createStub(HttpKernelInterface::class), static fn (): Response => new Response(), $request, HttpKernelInterface::MAIN_REQUEST));
        self::assertSame(7, $acting->getCurrentUserId());

        $authenticator->logout();
        self::assertNull($acting->getCurrentUserId());
        $session->save();

        self::assertNull($acting->getCurrentUserId());
        self::assertFalse($session->isStarted());
    }

    /**
     * @return array<string, int|string>
     */
    private function who(LogTrace $trace): array
    {
        return array_diff_key($trace->of('order_created'), ['requestId' => 1, 'version' => 1, 'environment' => 1, 'event' => 1]);
    }

    /**
     * @param callable(): UserContextResolverInterface|UserContextResolverInterface $context
     */
    private function trace(callable|UserContextResolverInterface $context): LogTrace
    {
        return new LogTrace(new RequestId(), userContext: $context instanceof UserContextResolverInterface ? $context : $context(...));
    }

    private function resolver(int|string|null $id, ?Impersonation $impersonation = null): UserContextResolverInterface
    {
        return new readonly class($id, $impersonation) implements UserContextResolverInterface {
            public function __construct(private int|string|null $id, private ?Impersonation $impersonation) {}

            public function getCurrentUserId(): int|string|null
            {
                return $this->id;
            }

            public function getImpersonation(): ?Impersonation
            {
                return $this->impersonation;
            }
        };
    }
}
