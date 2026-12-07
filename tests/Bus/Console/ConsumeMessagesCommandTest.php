<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Console;

use Middag\Framework\Bus\Console\ConsumeMessagesCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * `messenger:consume --stop-when-empty` drains the receivers and returns as
 * soon as a round finds nothing, and leaves no listener behind.
 *
 * @internal
 */
#[CoversClass(ConsumeMessagesCommand::class)]
final class ConsumeMessagesCommandTest extends TestCase
{
    #[Test]
    public function stopWhenEmptyDrainsTheQueueAndReturns(): void
    {
        $handled = [];
        $transport = new InMemoryTransport();
        $transport->send(new Envelope(new stdClass()));
        $transport->send(new Envelope(new stdClass()));

        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            stdClass::class => [static function (stdClass $message) use (&$handled): void {
                $handled[] = $message;
            }],
        ]))]);
        $dispatcher = new EventDispatcher();
        $command = new ConsumeMessagesCommand(
            new RoutableMessageBus(new ServiceLocator(['messenger.bus.default' => static fn (): MessageBus => $bus]), $bus),
            new ServiceLocator(['async' => static fn (): InMemoryTransport => $transport]),
            $dispatcher,
            receiverNames: ['async'],
            busIds: ['messenger.bus.default'],
        );

        $start = microtime(true);
        $status = (new CommandTester($command))->execute(['receivers' => ['async'], '--stop-when-empty' => true, '--time-limit' => 10]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertLessThan(5.0, microtime(true) - $start, 'the worker waited for the time limit instead of stopping when empty');
        self::assertCount(2, $handled);
        self::assertSame([], $transport->get(), 'the queue is drained');
        self::assertSame([], $dispatcher->getListeners(WorkerRunningEvent::class), 'the idle listener is removed after the run');
    }

    #[Test]
    public function theOptionIsDeclared(): void
    {
        $command = new ConsumeMessagesCommand(
            new RoutableMessageBus(new ServiceLocator([])),
            new ServiceLocator([]),
            new EventDispatcher(),
        );

        self::assertTrue($command->getDefinition()->hasOption(ConsumeMessagesCommand::STOP_WHEN_EMPTY));
        self::assertSame('messenger:consume', $command->getName());
    }
}
