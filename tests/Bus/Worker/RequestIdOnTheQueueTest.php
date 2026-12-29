<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Worker;

use DateTimeImmutable;
use Middag\Framework\Bus\Context\RequestIdStamp;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Worker\RequestIdListener;
use Middag\Framework\Logging\NullOriginResolver;
use Middag\Framework\Logging\WorkInHand;
use Middag\Framework\Observability\RequestId;
use Middag\Framework\Tests\Bus\Serializer\Fixture\FlakyHandler;
use Middag\Framework\Tests\Bus\Serializer\Fixture\RetryCommand;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Component\Scheduler\Trigger\CallbackTrigger;

/**
 * The id of the request goes with the message, and comes back in the worker.
 *
 * @internal
 */
#[CoversClass(RequestIdListener::class)]
#[CoversClass(RequestIdStamp::class)]
final class RequestIdOnTheQueueTest extends TestCase
{
    private ContainerBuilder $container;

    private RequestId $id;

    /** @var list<array{string, null|string}> what the worker did, and the id at that moment */
    private array $seen = [];

    protected function setUp(): void
    {
        FlakyHandler::$failuresLeft = PHP_INT_MAX;
        $this->container = BusContainer::build(
            [FlakyHandler::class],
            options: new MessengerOptions(
                ['async' => new TransportOptions('in-memory://', retryStrategy: ['max_retries' => 1, 'delay' => 0, 'jitter' => 0]), 'failed' => new TransportOptions('in-memory://')],
                'failed',
                routing: [RetryCommand::class => ['async']],
            ),
            customize: static function (ContainerBuilder $container): void {
                $container->getDefinition(RequestId::class)->setPublic(true);
                $container->getDefinition(WorkInHand::class)->setPublic(true);
            },
        );

        $id = $this->container->get(RequestId::class);
        self::assertInstanceOf(RequestId::class, $id);
        $this->id = $id;

        foreach ([WorkerMessageReceivedEvent::class => 'received', WorkerMessageFailedEvent::class => 'failed', WorkerMessageHandledEvent::class => 'handled'] as $event => $name) {
            $this->container->get('event_dispatcher')->addListener($event, function () use ($name): void {
                $this->seen[] = [$name, $this->id->current()];
            });
        }
    }

    #[Test]
    public function theWorkHasTheIdOfTheRequestAlsoInEachRetryAndInItsFailure(): void
    {
        $this->id->set('r-1');
        $this->send();
        $this->id->set('r-2');

        $this->work();

        // The handler always fails, and the message is tried once more.
        self::assertSame([['received', 'r-1'], ['failed', 'r-1'], ['received', 'r-1'], ['failed', 'r-1']], $this->seen);
        self::assertSame('r-2', $this->id->current(), 'the id of who runs the worker is back');
    }

    #[Test]
    public function aMessageWithNoIdGetsOneOfItsOwnAndKeepsItInTheRetry(): void
    {
        $this->send();
        $this->send();

        $this->work();

        $ids = array_count_values(array_column($this->seen, 1));
        self::assertCount(2, $ids, 'one for each message');
        self::assertSame([4, 4], array_values($ids), 'the same one in the two attempts');
        self::assertNull($this->id->current());
    }

    #[Test]
    public function anIdThatTheSenderSaidStays(): void
    {
        $this->id->set('r-1');
        $this->container->get('messenger.bus.default')->dispatch(new RetryCommand('x'), [new RequestIdStamp('own')]);

        $this->work();

        self::assertSame(['own'], array_values(array_unique(array_column($this->seen, 1))));
    }

    #[Test]
    public function aLineOfTheWorkSaysWhetherAScheduleStartedIt(): void
    {
        $work = $this->container->get(WorkInHand::class);
        self::assertInstanceOf(WorkInHand::class, $work);
        $origins = [];
        $this->container->get('event_dispatcher')->addListener(WorkerMessageFailedEvent::class, static function () use ($work, &$origins): void {
            $origins[] = (new NullOriginResolver($work))->resolve();
        });
        $trigger = new CallbackTrigger(static fn (): ?DateTimeImmutable => null);

        $this->container->get('messenger.bus.default')->dispatch(new RetryCommand('x'), [new ScheduledStamp(new MessageContext('nightly', 'n1', $trigger, new DateTimeImmutable()))]);
        $this->send();
        $this->work();

        sort($origins);
        self::assertSame(['cron', 'cron', 'task', 'task'], $origins);
        self::assertSame('cli', (new NullOriginResolver($work))->resolve(), 'the worker goes on');
    }

    private function send(): void
    {
        $this->container->get('messenger.bus.default')->dispatch(new RetryCommand('x'));
    }

    private function work(): void
    {
        BusContainer::drain($this->container, ['async' => $this->container->get('messenger.transport.async')]);
    }
}
