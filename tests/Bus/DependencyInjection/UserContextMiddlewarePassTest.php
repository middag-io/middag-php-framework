<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\DependencyInjection;

use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Bus\DependencyInjection\BusOptions;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\DependencyInjection\UserContextMiddlewarePass;
use Middag\Framework\Bus\MessageBusFactory;
use Middag\Framework\Bus\Middleware\ProfilingMiddleware;
use Middag\Framework\Bus\Middleware\RejectLostDeliveryMiddleware;
use Middag\Framework\Bus\Middleware\UserContextFrame;
use Middag\Framework\Bus\Middleware\UserContextFrameMiddleware;
use Middag\Framework\Bus\Middleware\UserContextMiddleware;
use Middag\Framework\Bus\NullUserContextResolver;
use Middag\Framework\Observability\Contract\ProfileCollectorInterface;
use Middag\Framework\Observability\ProfileCollector;
use Middag\Framework\Tests\Bus\Fixture\UserContext\BatchItem;
use Middag\Framework\Tests\Bus\Fixture\UserContext\BatchItemHandler;
use Middag\Framework\Tests\Bus\Fixture\UserContext\InlineMessage;
use Middag\Framework\Tests\Bus\Fixture\UserContext\QueueReceiver;
use Middag\Framework\Tests\Bus\Fixture\UserContext\SentMessage;
use Middag\Framework\Tests\Bus\Fixture\UserContext\SettableUserContextResolver;
use Middag\Framework\Tests\Bus\Fixture\UserContext\UserContextHandlers;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\DispatchAfterCurrentBusMiddleware;
use Symfony\Component\Messenger\Middleware\RejectRedeliveredMessageMiddleware;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;

/**
 * FW-008, "Who stamps the user context": the pass puts the middleware right
 * before `dispatch_after_current_bus` on every bus when a resolver other than
 * the null one is bound, and leaves FrameworkBundle's stack otherwise; one
 * frame serves every bus.
 *
 * @internal
 */
#[CoversClass(UserContextMiddlewarePass::class)]
#[CoversClass(MessengerDefinitions::class)]
#[CoversClass(UserContextFrame::class)]
#[CoversClass(UserContextFrameMiddleware::class)]
final class UserContextMiddlewarePassTest extends TestCase
{
    #[Test]
    public function withoutAResolverTheCompilePassesAndTheStackIsFrameworkBundles(): void
    {
        $container = BusContainer::build();

        self::assertNotContains(UserContextMiddleware::class, BusContainer::stack($this->bus($container)));
        self::assertFalse($container->hasDefinition(UserContextMiddlewarePass::MIDDLEWARE_ID));
    }

    #[Test]
    public function theNullResolverLeavesTheStackAsFrameworkBundles(): void
    {
        $container = BusContainer::build(customize: static function (ContainerBuilder $container): void {
            $container->register(NullUserContextResolver::class, NullUserContextResolver::class);
            $container->setAlias(UserContextResolverInterface::class, NullUserContextResolver::class);
        });

        self::assertNotContains(UserContextMiddleware::class, BusContainer::stack($this->bus($container)));
    }

    #[Test]
    public function aBoundResolverPutsTheMiddlewareRightBeforeDispatchAfterCurrentBus(): void
    {
        $stack = BusContainer::stack($this->bus($this->container()));
        $position = array_search(UserContextMiddleware::class, $stack, true);

        self::assertIsInt($position);
        self::assertSame(DispatchAfterCurrentBusMiddleware::class, $stack[$position + 1]);
        self::assertSame(UserContextFrameMiddleware::class, $stack[$position + 2]);
    }

    #[Test]
    public function withTheProfilerTooProfilingStaysFirst(): void
    {
        $stack = BusContainer::stack($this->bus(BusContainer::build(customize: static function (ContainerBuilder $container): void {
            $container->register(UserContextResolverInterface::class, SettableUserContextResolver::class);
            $container->register(ProfileCollectorInterface::class, ProfileCollector::class);
        })));

        self::assertSame(ProfilingMiddleware::class, $stack[0]);
        self::assertSame(DispatchAfterCurrentBusMiddleware::class, $stack[array_search(UserContextMiddleware::class, $stack, true) + 1]);
    }

    #[Test]
    public function theFactoryWithAResolverBuildsTheSameStackAsTheContainer(): void
    {
        $container = $this->container();

        $fromContainer = array_values(array_filter(
            BusContainer::stack($this->bus($container)),
            static fn (string $class): bool => 'Symfony\Component\Messenger\Middleware\DecodeFailedMessageMiddleware' !== $class,
        ));
        $fromFactory = BusContainer::stack((new MessageBusFactory())->create(
            new HandlersLocator([]),
            new SendersLocator([], $container),
            userContext: new SettableUserContextResolver(),
        ));

        // The factory has no failure transport, so it keeps Symfony's own class.
        self::assertSame(
            array_map(static fn (string $class): string => $class === RejectLostDeliveryMiddleware::class ? RejectRedeliveredMessageMiddleware::class : $class, $fromContainer),
            $fromFactory,
        );
    }

    #[Test]
    public function aDispatchOnAnotherBusWhileHandlingAReceivedEnvelopeInheritsItsContext(): void
    {
        $container = $this->container();
        $other = $container->get('messenger.bus.other.public');
        self::assertInstanceOf(MessageBusInterface::class, $other);

        $received = new InlineMessage(static fn (): Envelope => $other->dispatch(new SentMessage('nested'), [new TransportNamesStamp(['async'])]));
        $this->bus($container)->dispatch($received, [new ReceivedStamp('async'), new UserContextStamp(42)]);

        $sent = $this->transport($container)->getSent();
        self::assertCount(1, $sent);
        self::assertSame(42, $sent[0]->last(UserContextStamp::class)?->getUserId(), 'the frame is one per process, not one per bus');
    }

    #[Test]
    public function aSendFromTheContainerCarriesTheResolversUser(): void
    {
        $container = $this->container();
        $this->bus($container)->dispatch(new SentMessage(), [new TransportNamesStamp(['async'])]);

        self::assertSame('resolved', $this->transport($container)->getSent()[0]->last(UserContextStamp::class)?->getUserId());
    }

    #[Test]
    public function aBatchFlushRunsInTheFrameOfOneItemSoEachItemStampsItsOwnDispatch(): void
    {
        foreach ([false => [2, 2], true => [1, 2]] as $stampEachItem => $expected) {
            $container = $this->container([BatchItemHandler::class]);
            $inbox = new QueueReceiver(...array_map(
                static fn (int $userId): Envelope => new Envelope(new BatchItem($userId, (bool) $stampEachItem), [new UserContextStamp($userId)]),
                [1, 2],
            ));

            BusContainer::drain($container, ['inbox' => $inbox]);
            self::assertCount(2, $inbox->acked, 'each item is handled once and acknowledged');

            $users = array_map(static fn (Envelope $envelope): int|string|null => $envelope->last(UserContextStamp::class)?->getUserId(), $this->transport($container)->getSent());
            self::assertSame($expected, $users, $stampEachItem ? 'stamped per item' : 'the flush runs in the frame of the item that filled the batch: both follow-ups take its user');
        }
    }

    #[Test]
    public function runTwiceTheBusKeepsOneUserContextEntry(): void
    {
        $container = $this->rawBus([['id' => 'add_bus_name_stamp_middleware'], ['id' => 'dispatch_after_current_bus']], resolver: true);

        (new UserContextMiddlewarePass())->process($container);
        (new UserContextMiddlewarePass())->process($container);

        self::assertSame(['add_bus_name_stamp_middleware', 'middag_user_context', 'dispatch_after_current_bus', 'middag_user_context_frame'], array_column($container->getParameter('messenger.bus.raw.middleware'), 'id'));
    }

    #[Test]
    public function withoutAResolverThePassRemovesTheEntryAndTheDefinition(): void
    {
        $container = $this->rawBus([['id' => 'add_bus_name_stamp_middleware'], ['id' => 'middag_user_context'], 'not-an-entry', ['id' => 'dispatch_after_current_bus'], ['id' => 'middag_user_context_frame']], resolver: false);

        (new UserContextMiddlewarePass())->process($container);

        self::assertSame([['id' => 'add_bus_name_stamp_middleware'], 'not-an-entry', ['id' => 'dispatch_after_current_bus']], $container->getParameter('messenger.bus.raw.middleware'));
        self::assertFalse($container->hasDefinition(UserContextMiddlewarePass::MIDDLEWARE_ID));
        self::assertFalse($container->hasDefinition(UserContextMiddlewarePass::FRAME_MIDDLEWARE_ID));
        self::assertTrue($container->hasDefinition(UserContextMiddlewarePass::FRAME_ID), 'the frame stays; unused, it leaves at the compile');
    }

    /**
     * @param list<mixed>  $stack
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('stacksWithoutDispatchAfterCurrentBus')]
    public function withoutDispatchAfterCurrentBusItGoesAfterTheBusNameStampOrFirst(array $stack, array $expected): void
    {
        $container = $this->rawBus($stack, resolver: true);

        (new UserContextMiddlewarePass())->process($container);

        self::assertSame($expected, array_column($container->getParameter('messenger.bus.raw.middleware'), 'id'));
    }

    /**
     * @return iterable<string, array{list<mixed>, list<string>}>
     */
    public static function stacksWithoutDispatchAfterCurrentBus(): iterable
    {
        yield 'after the bus name stamp' => [[['id' => 'add_default_stamps_middleware'], ['id' => 'add_bus_name_stamp_middleware'], ['id' => 'send_message']], ['add_default_stamps_middleware', 'add_bus_name_stamp_middleware', 'middag_user_context', 'middag_user_context_frame', 'send_message']];

        yield 'first, with neither' => [[['id' => 'send_message'], ['id' => 'handle_message']], ['middag_user_context', 'middag_user_context_frame', 'send_message', 'handle_message']];
    }

    #[Test]
    #[DataProvider('halves')]
    public function withOneHalfRemovedNeitherHalfJoinsTheStack(string $removed): void
    {
        $container = $this->rawBus([['id' => 'dispatch_after_current_bus']], resolver: true);
        $container->removeDefinition($removed);

        (new UserContextMiddlewarePass())->process($container);

        self::assertSame(['dispatch_after_current_bus'], array_column($container->getParameter('messenger.bus.raw.middleware'), 'id'), 'one half alone would stamp without framing, or frame without stamping');
        self::assertFalse($container->hasDefinition(UserContextMiddlewarePass::MIDDLEWARE_ID));
        self::assertFalse($container->hasDefinition(UserContextMiddlewarePass::FRAME_MIDDLEWARE_ID));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function halves(): iterable
    {
        yield 'the stamping half' => [UserContextMiddlewarePass::MIDDLEWARE_ID];

        yield 'the frame half' => [UserContextMiddlewarePass::FRAME_MIDDLEWARE_ID];
    }

    #[Test]
    public function aBusWithoutAMiddlewareListIsLeftAlone(): void
    {
        $container = $this->rawBus([['id' => 'dispatch_after_current_bus']], resolver: true);

        (new UserContextMiddlewarePass())->process($container);

        self::assertFalse($container->hasParameter('messenger.bus.bare_first.middleware'));
        self::assertSame('not-a-list', $container->getParameter('messenger.bus.odd_first.middleware'));
        self::assertSame(['middag_user_context', 'dispatch_after_current_bus', 'middag_user_context_frame'], array_column($container->getParameter('messenger.bus.raw.middleware'), 'id'), 'the buses after them still get it');
    }

    /**
     * @param list<class-string> $handlers
     */
    private function container(array $handlers = [UserContextHandlers::class]): ContainerBuilder
    {
        return BusContainer::build(
            $handlers,
            new MessengerOptions(
                transports: ['async' => new TransportOptions('in-memory://'), 'inbox' => new TransportOptions('in-memory://'), 'failed' => new TransportOptions('in-memory://')],
                failureTransport: 'failed',
                buses: ['messenger.bus.default' => new BusOptions(), 'messenger.bus.other' => new BusOptions()],
                defaultBus: 'messenger.bus.default',
            ),
            static function (ContainerBuilder $container): void {
                $container->register(UserContextResolverInterface::class, SettableUserContextResolver::class)
                    ->setProperty('userId', 'resolved');
                $container->setAlias('messenger.bus.other.public', 'messenger.bus.other')->setPublic(true);
            },
        );
    }

    /**
     * @param list<mixed> $stack
     */
    private function rawBus(array $stack, bool $resolver): ContainerBuilder
    {
        $container = new ContainerBuilder();
        MessengerDefinitions::register($container);

        if ($resolver) {
            $container->register(UserContextResolverInterface::class, SettableUserContextResolver::class);
        }

        // Two buses the pass skips come before the one it changes.
        foreach (['messenger.bus.bare_first', 'messenger.bus.odd_first', 'messenger.bus.raw'] as $id) {
            $container->register($id)->addTag('messenger.bus');
        }

        $container->setParameter('messenger.bus.odd_first.middleware', 'not-a-list');
        $container->setParameter('messenger.bus.raw.middleware', $stack);

        return $container;
    }

    private function bus(ContainerBuilder $container): MessageBus
    {
        $bus = $container->get('messenger.bus.default');
        self::assertInstanceOf(MessageBus::class, $bus);

        return $bus;
    }

    private function transport(ContainerBuilder $container): InMemoryTransport
    {
        $transport = $container->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }
}
