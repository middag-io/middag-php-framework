<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime\Internal;

use InvalidArgumentException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Throwable;

/**
 * The console of a standalone application: Symfony's, with two rules of its
 * own (FW-025, Console).
 *
 * - A command called wrong ends with 2 (`Command::INVALID`): a name, an option
 *   or an argument that does not exist, is missing or has a value refused with
 *   the console's `InvalidArgumentException`. A command that fails while it
 *   works still ends with 1.
 * - With no terminal, nobody answers: a yes or no question receives no, also
 *   when its default is yes ({@see UnattendedInput}).
 *
 * @internal
 */
final class StandaloneConsole extends Application
{
    /** Before the listeners of the application, so one of them may choose another code. */
    private const int PRIORITY = 1024;

    public function __construct(string $name, EventDispatcherInterface $dispatcher)
    {
        parent::__construct($name);

        $dispatcher->addListener(ConsoleEvents::ERROR, self::onError(...), self::PRIORITY);
        $this->setDispatcher($dispatcher);
    }

    public function doRun(InputInterface $input, OutputInterface $output): int
    {
        if (!$input instanceof UnattendedInput && !self::isAttended($input)) {
            $input->setInteractive(false);
            $input = new UnattendedInput($input);
        }

        return parent::doRun($input, $output);
    }

    private static function onError(ConsoleErrorEvent $event): void
    {
        $error = $event->getError();

        if (0 === $error->getCode() && self::isWrongCall($error)) {
            $event->setExitCode(Command::INVALID);
        }
    }

    /**
     * The mistakes of a call are the console's own invalid arguments, a command
     * or an option that does not exist among them.
     *
     * Symfony reports a missing argument or an unknown option with the same
     * class a command may use for any failure, so that one counts only when
     * the input itself threw it. Newer versions throw a class below it.
     */
    private static function isWrongCall(Throwable $error): bool
    {
        return ($error instanceof InvalidArgumentException && $error instanceof ExceptionInterface)
            || ($error instanceof RuntimeException && is_a($error->getTrace()[0]['class'] ?? '', InputInterface::class, true));
    }

    /**
     * Someone can answer: the caller did not say otherwise, and there is a
     * terminal, or a stream of answers the caller gave.
     */
    private static function isAttended(InputInterface $input): bool
    {
        if (!$input->isInteractive()) {
            return false;
        }

        return ($input instanceof StreamableInputInterface && null !== $input->getStream())
            || (\defined('STDIN') && \is_resource(\STDIN) && stream_isatty(\STDIN));
    }
}
