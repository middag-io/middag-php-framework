<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Middleware;

use Closure;
use Middag\Framework\Bus\Context\Impersonation;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Bus\MessageBusFactory;
use Middag\Framework\Bus\Middleware\UserContextFrame;
use Middag\Framework\Bus\Middleware\UserContextFrameMiddleware;
use Middag\Framework\Bus\Middleware\UserContextMiddleware;
use Middag\Framework\Tests\Bus\Fixture\UserContext\InlineMessage;
use Middag\Framework\Tests\Bus\Fixture\UserContext\SentMessage;
use Middag\Framework\Tests\Bus\Fixture\UserContext\SettableUserContextResolver;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\DispatchAfterCurrentBusMiddleware;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;

/**
 * FW-008, "Who stamps the user context": the rules of the middleware, on the
 * plain stack of {@see MessageBusFactory}, where it sits right before
 * `DispatchAfterCurrentBusMiddleware`.
 *
 * @internal
 */
#[CoversClass(UserContextMiddleware::class)]
#[CoversClass(MessageBusFactory::class)]
#[CoversClass(UserContextFrame::class)]
#[CoversClass(UserContextFrameMiddleware::class)]
final class UserContextMiddlewareTest extends TestCase
{
    private InMemoryTransport $transport;

    private SettableUserContextResolver $resolver;

    private MessageBus $bus;

    protected function setUp(): void
    {
        $this->transport = new InMemoryTransport();
        $this->resolver = new SettableUserContextResolver();
        $this->resolver->userId = 7;

        $this->bus = (new MessageBusFactory())->create(
            new HandlersLocator([
                SentMessage::class => [static function (SentMessage $message): void {
                    if ($message->then instanceof Closure) {
                        ($message->then)();
                    }
                }],
                InlineMessage::class => [static function (InlineMessage $message): void {
                    if ($message->then instanceof Closure) {
                        ($message->then)();
                    }
                }],
            ]),
            new SendersLocator(
                [SentMessage::class => ['async']],
                new ServiceLocator(['async' => fn (): InMemoryTransport => $this->transport]),
            ),
            userContext: $this->resolver,
        );
    }

    #[Test]
    public function itSitsRightBeforeDispatchAfterCurrentBus(): void
    {
        $stack = BusContainer::stack($this->bus);
        $position = array_search(UserContextMiddleware::class, $stack, true);

        self::assertIsInt($position);
        self::assertSame(DispatchAfterCurrentBusMiddleware::class, $stack[$position + 1]);
        self::assertSame(UserContextFrameMiddleware::class, $stack[$position + 2]);
    }

    #[Test]
    public function withoutAResolverOrWithoutSendersTheFactoryAddsNone(): void
    {
        $senders = new SendersLocator([], new ServiceLocator([]));

        self::assertNotContains(UserContextMiddleware::class, BusContainer::stack((new MessageBusFactory())->create(new HandlersLocator([]), $senders)));
        self::assertNotContains(UserContextMiddleware::class, BusContainer::stack((new MessageBusFactory())->create(new HandlersLocator([]), userContext: $this->resolver)));
    }

    #[Test]
    public function aSentMessageCarriesTheUserOfTheResolver(): void
    {
        $this->bus->dispatch(new SentMessage());

        self::assertSame([7], $this->sentUserIds());
        self::assertSame(1, $this->resolver->calls);
    }

    #[Test]
    public function aMessageSentWhileAPersonActsAsAnotherCarriesTheTwoNamesAndTheLimit(): void
    {
        $this->resolver->userId = 42;
        $this->resolver->impersonation = new Impersonation(7, ['course' => 3]);

        $this->bus->dispatch(new SentMessage());

        $stamp = $this->transport->getSent()[0]->last(UserContextStamp::class);
        self::assertSame(42, $stamp?->getUserId());
        self::assertSame(7, $stamp->getImpersonation()?->actorId);
        self::assertSame(['course' => 3], $stamp->getImpersonation()->limit);
    }

    #[Test]
    public function whatAHandlerSendsKeepsTheTwoNamesOfTheMessageInHand(): void
    {
        $impersonation = new Impersonation(7, ['course' => 3]);
        $received = new SentMessage('received', fn (): Envelope => $this->bus->dispatch(new SentMessage('nested')));

        $this->bus->dispatch($received, [new ReceivedStamp('async'), new UserContextStamp(42, $impersonation)]);

        self::assertSame($impersonation, $this->transport->getSent()[0]->last(UserContextStamp::class)?->getImpersonation());
        self::assertSame(0, $this->resolver->calls);
    }

    #[Test]
    public function aStringIdKeepsItsType(): void
    {
        $this->resolver->userId = '0b7e-uuid';
        $this->bus->dispatch(new SentMessage());

        self::assertSame(['0b7e-uuid'], $this->sentUserIds());
    }

    #[Test]
    public function anAnonymousRequestSendsAnExplicitNull(): void
    {
        $this->resolver->userId = null;
        $this->bus->dispatch(new SentMessage());

        self::assertSame([null], $this->sentUserIds());
        self::assertCount(1, $this->transport->getSent()[0]->all(UserContextStamp::class));
    }

    #[Test]
    #[DataProvider('explicitUsers')]
    public function anExplicitStampWinsAndTheResolverIsNotAsked(int|string|null $userId): void
    {
        $this->bus->dispatch(new SentMessage(), [new UserContextStamp($userId)]);

        self::assertSame([$userId], $this->sentUserIds());
        self::assertCount(1, $this->transport->getSent()[0]->all(UserContextStamp::class));
        self::assertSame(0, $this->resolver->calls);
    }

    /**
     * @return iterable<string, array{null|int|string}>
     */
    public static function explicitUsers(): iterable
    {
        yield 'another user' => [42];

        yield 'the system (null)' => [null];
    }

    #[Test]
    public function aMessageNoSenderTakesIsNotStampedAndTheResolverIsNotAsked(): void
    {
        $envelope = $this->bus->dispatch(new InlineMessage());

        self::assertNull($envelope->last(UserContextStamp::class));
        self::assertSame(0, $this->resolver->calls);
    }

    #[Test]
    public function aTransportNamesStampCountsAsSending(): void
    {
        $this->bus->dispatch(new InlineMessage(), [new TransportNamesStamp(['async'])]);

        self::assertSame([7], $this->sentUserIds());
    }

    #[Test]
    public function aReceivedEnvelopeIsNeverStamped(): void
    {
        $envelope = $this->bus->dispatch(new SentMessage(), [new ReceivedStamp('async')]);

        self::assertNull($envelope->last(UserContextStamp::class));
        self::assertSame([], $this->transport->getSent());
        self::assertSame(0, $this->resolver->calls);
    }

    /**
     * @param list<UserContextStamp> $stamps
     */
    #[Test]
    #[DataProvider('receivedContexts')]
    public function aDispatchWhileHandlingAReceivedEnvelopeInheritsItsContext(array $stamps, int|string|null $expected): void
    {
        $received = new SentMessage('received', fn (): Envelope => $this->bus->dispatch(new SentMessage('nested')));

        $this->bus->dispatch($received, [new ReceivedStamp('async'), ...$stamps]);

        self::assertSame([$expected], $this->sentUserIds());
        self::assertSame(0, $this->resolver->calls, 'a worker process user is not who asked for the work');
    }

    /**
     * @return iterable<string, array{list<UserContextStamp>, null|int|string}>
     */
    public static function receivedContexts(): iterable
    {
        yield 'a user' => [[new UserContextStamp(42)], 42];

        yield 'an explicit null' => [[new UserContextStamp(null)], null];

        yield 'no stamp' => [[], null];
    }

    #[Test]
    public function aDeferredDispatchInheritsTheContextOfTheMomentOfTheDispatch(): void
    {
        // dispatch_after_current_bus holds it until the received handling has
        // finished: stamped later, it would get the resolver's 7.
        $received = new SentMessage('received', fn (): Envelope => $this->bus->dispatch(new SentMessage('nested'), [new DispatchAfterCurrentBusStamp()]));

        $this->bus->dispatch($received, [new ReceivedStamp('async'), new UserContextStamp(42)]);

        self::assertSame([42], $this->sentUserIds());
        self::assertSame(0, $this->resolver->calls);
    }

    #[Test]
    public function aSyncDispatchInsideAReceivedHandlingKeepsTheFrameForItsOwnNestedDispatch(): void
    {
        $received = new SentMessage('received', fn (): Envelope => $this->bus->dispatch(new InlineMessage(
            fn (): Envelope => $this->bus->dispatch(new SentMessage('nested')),
        )));

        $this->bus->dispatch($received, [new ReceivedStamp('async'), new UserContextStamp(42)]);

        self::assertSame([42], $this->sentUserIds());
    }

    #[Test]
    #[DataProvider('explicitSyncUsers')]
    public function anExplicitStampOnASyncDispatchOpensAFrameItsNestedDispatchInherits(int|string|null $userId): void
    {
        $this->bus->dispatch(new InlineMessage(fn (): Envelope => $this->bus->dispatch(new SentMessage('nested'))), [new UserContextStamp($userId)]);

        self::assertSame([$userId], $this->sentUserIds());
        self::assertSame(0, $this->resolver->calls);
    }

    /**
     * @return iterable<string, array{null|int|string}>
     */
    public static function explicitSyncUsers(): iterable
    {
        yield 'null, as the system' => [null];

        yield 'another user' => [42];
    }

    #[Test]
    public function aSyncDispatchWithoutAStampLeavesTheNestedDispatchToTheResolver(): void
    {
        $this->bus->dispatch(new InlineMessage(fn (): Envelope => $this->bus->dispatch(new SentMessage('nested'))));

        self::assertSame([7], $this->sentUserIds());
        self::assertSame(1, $this->resolver->calls);
    }

    #[Test]
    public function anExceptionOfTheResolverSendsNothing(): void
    {
        $this->resolver->fails = true;

        try {
            $this->bus->dispatch(new SentMessage());
            self::fail('The exception of the resolver must propagate.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('The user store is unreachable.', $runtimeException->getMessage());
        }

        self::assertSame([], $this->transport->getSent());
    }

    #[Test]
    public function theFrameIsClosedAfterAHandlerThrows(): void
    {
        $received = new SentMessage('received', static function (): never {
            throw new RuntimeException('handler failed');
        });

        try {
            $this->bus->dispatch($received, [new ReceivedStamp('async'), new UserContextStamp(42)]);
            self::fail('The handler failure must propagate.');
        } catch (HandlerFailedException) {
        }

        $this->bus->dispatch(new SentMessage('after'));

        self::assertSame([7], $this->sentUserIds(), 'the frame of the failed handling leaked into the next dispatch');
    }

    #[Test]
    public function aDeferredInProcessDispatchWithAnExplicitNullKeepsItInsideARequest(): void
    {
        // A request of user 7 defers system work stamped null; that work sends.
        $this->bus->dispatch(new InlineMessage(fn (): Envelope => $this->bus->dispatch(
            new InlineMessage(fn (): Envelope => $this->bus->dispatch(new SentMessage('nested'))),
            [new UserContextStamp(null), new DispatchAfterCurrentBusStamp()],
        )));

        self::assertSame([null], $this->sentUserIds(), 'the request user leaked into deferred system work');
    }

    #[Test]
    public function aDeferredInProcessDispatchWithAnExplicitUserKeepsItInsideAReceivedHandling(): void
    {
        $received = new SentMessage('received', fn (): Envelope => $this->bus->dispatch(
            new InlineMessage(fn (): Envelope => $this->bus->dispatch(new SentMessage('nested'))),
            [new UserContextStamp(99), new DispatchAfterCurrentBusStamp()],
        ));

        $this->bus->dispatch($received, [new ReceivedStamp('async'), new UserContextStamp(42)]);

        self::assertSame([99], $this->sentUserIds());
    }

    #[Test]
    public function aDeferredInProcessDispatchWithoutAStampKeepsTheFrameOfItsDispatcher(): void
    {
        // Explicit null on the outer sync dispatch: its deferred unstamped
        // follow-up is handled after that handling, and still inherits null.
        $this->bus->dispatch(new InlineMessage(fn (): Envelope => $this->bus->dispatch(
            new InlineMessage(fn (): Envelope => $this->bus->dispatch(new SentMessage('nested'))),
            [new DispatchAfterCurrentBusStamp()],
        )), [new UserContextStamp(null)]);

        self::assertSame([null], $this->sentUserIds());
        self::assertSame(0, $this->resolver->calls);
    }

    #[Test]
    public function aResolverGivenAsAClosureIsBuiltOnlyWhenASendAsksIt(): void
    {
        $built = 0;
        $middleware = new UserContextMiddleware(
            function () use (&$built): SettableUserContextResolver {
                ++$built;

                return $this->resolver;
            },
            new SendersLocator([SentMessage::class => ['async']], new ServiceLocator(['async' => fn (): InMemoryTransport => $this->transport])),
            new UserContextFrame(),
        );
        $end = new class implements StackInterface, MiddlewareInterface {
            public function next(): MiddlewareInterface
            {
                return $this;
            }

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                return $envelope;
            }
        };

        $middleware->handle(new Envelope(new SentMessage(), [new ReceivedStamp('async')]), $end);
        self::assertSame(0, $built, 'a received envelope does not build the resolver');

        $sent = $middleware->handle(new Envelope(new SentMessage()), $end);
        self::assertSame(1, $built);
        self::assertSame(7, $sent->last(UserContextStamp::class)?->getUserId());
    }

    /**
     * @return list<null|int|string> the user id of every sent envelope, in order
     */
    private function sentUserIds(): array
    {
        return array_map(
            static function (Envelope $envelope): int|string|null {
                $stamp = $envelope->last(UserContextStamp::class);
                self::assertInstanceOf(UserContextStamp::class, $stamp, 'a sent envelope without a user context stamp');

                return $stamp->getUserId();
            },
            $this->transport->getSent(),
        );
    }
}
