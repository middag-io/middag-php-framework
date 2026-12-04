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

use Middag\Framework\Bus\DependencyInjection\MessengerConsoleCommands;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Command\ConsumeMessagesCommand;
use Symfony\Component\Messenger\Command\FailedMessagesRemoveCommand;
use Symfony\Component\Messenger\Command\FailedMessagesRetryCommand;
use Symfony\Component\Messenger\Command\FailedMessagesShowCommand;
use Symfony\Component\Scheduler\Command\DebugCommand;

/**
 * The console commands a console application can load from the compiled
 * container (FW-008, The worker; FW-025, Console).
 *
 * @internal
 */
#[CoversClass(MessengerConsoleCommands::class)]
final class MessengerConsoleCommandsTest extends TestCase
{
    private const array COMMANDS = [
        MessengerConsoleCommands::CONSUME => [ConsumeMessagesCommand::class, 'messenger:consume'],
        MessengerConsoleCommands::FAILED_SHOW => [FailedMessagesShowCommand::class, 'messenger:failed:show'],
        MessengerConsoleCommands::FAILED_RETRY => [FailedMessagesRetryCommand::class, 'messenger:failed:retry'],
        MessengerConsoleCommands::FAILED_REMOVE => [FailedMessagesRemoveCommand::class, 'messenger:failed:remove'],
        MessengerConsoleCommands::DEBUG_SCHEDULER => [DebugCommand::class, 'debug:scheduler'],
    ];

    #[Test]
    public function theCommandIdsExistInTheCompiledContainerAsTheSymfonyClasses(): void
    {
        $container = $this->compiled();

        foreach (self::COMMANDS as $id => [$class, $name]) {
            self::assertTrue($container->has($id), $id);

            $command = $container->get($id);

            self::assertInstanceOf($class, $command, $id);
            self::assertInstanceOf(Command::class, $command);
            self::assertSame($name, $command->getName(), $id);
        }
    }

    #[Test]
    public function theCommandsAreTaggedForTheConsoleCommandLoader(): void
    {
        $container = BusContainer::builder();

        foreach (array_keys(self::COMMANDS) as $id) {
            self::assertTrue($container->getDefinition($id)->hasTag('console.command'), $id);
        }
    }

    #[Test]
    public function consumeKnowsTheConfiguredConsumableTransportsAndTheFailedCommandsTheFailureTransport(): void
    {
        $container = $this->compiled();

        $consume = $container->getDefinition(MessengerConsoleCommands::CONSUME);
        self::assertSame(['async', 'failed'], $consume->getArgument(4));
        self::assertSame(['messenger.bus.default'], $consume->getArgument(6));

        foreach ([MessengerConsoleCommands::FAILED_SHOW, MessengerConsoleCommands::FAILED_RETRY, MessengerConsoleCommands::FAILED_REMOVE] as $id) {
            self::assertSame('failed', $container->getDefinition($id)->getArgument(0), $id);
        }
    }

    #[Test]
    public function aHostThatRegisteredACommandIdKeepsItsOwn(): void
    {
        $container = BusContainer::builder(customize: static function (ContainerBuilder $container): void {
            $container->register(MessengerConsoleCommands::DEBUG_SCHEDULER, 'stdClass');
        });

        self::assertSame('stdClass', $container->getDefinition(MessengerConsoleCommands::DEBUG_SCHEDULER)->getClass());
    }

    private function compiled(): ContainerBuilder
    {
        $container = BusContainer::builder(options: new MessengerOptions(
            transports: [
                'async' => new TransportOptions('in-memory://', failureTransport: 'failed'),
                'failed' => new TransportOptions('in-memory://'),
            ],
            failureTransport: 'failed',
        ));

        foreach (array_keys(self::COMMANDS) as $id) {
            $container->getDefinition($id)->setPublic(true);
        }

        $container->compile();

        return $container;
    }
}
