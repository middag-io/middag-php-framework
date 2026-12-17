<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\App\ConsoleEvents;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Records the console events it receives, through the event name aliases
 * (`console.command`, `console.error`, `console.terminate`) that the framework
 * registers for `#[AsEventListener]`.
 *
 * The record is static so the test reads it without the service having to be
 * public in the compiled container.
 *
 * @internal
 */
final class ConsoleErrorRecorder
{
    /** @var list<string> */
    public static array $seen = [];

    public static function reset(): void
    {
        self::$seen = [];
    }

    #[AsEventListener(event: ConsoleEvents::COMMAND)]
    public function onCommand(ConsoleCommandEvent $event): void
    {
        self::$seen[] = 'command:' . $event->getCommand()?->getName();
    }

    #[AsEventListener(event: ConsoleEvents::ERROR)]
    public function onError(ConsoleErrorEvent $event): void
    {
        self::$seen[] = 'error:' . $event->getError()->getMessage();
    }

    #[AsEventListener(event: ConsoleEvents::TERMINATE)]
    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        self::$seen[] = 'terminate:' . $event->getExitCode();
    }
}
