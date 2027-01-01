<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime\Internal;

use InvalidArgumentException;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\Redactor\ThrowableTextRedactor;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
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
 *   when its default is yes ({@see UnattendedInput}). The command then ends with
 *   3, so that a schedule sees that the work was not done, and the console says
 *   which option confirms.
 *
 * @internal
 */
final class StandaloneConsole extends Application
{
    /** The id of the redactor of the errors that the console shows. */
    public const string ERROR_REDACTOR_ID = 'middag.standalone.console.error_redactor';

    /** The code of a command that asked with nobody to answer, and ended as if it were well. */
    public const int NOT_CONFIRMED = 3;

    /** Before the listeners of the application, so one of them may choose another code. */
    private const int PRIORITY = 1024;

    private readonly ThrowableTextRedactor $errors;

    public function __construct(string $name, EventDispatcherInterface $dispatcher, ?ThrowableTextRedactor $errors = null)
    {
        parent::__construct($name);
        $this->errors = $errors ?? new ThrowableTextRedactor(new DefaultSecretRedactor());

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

    /**
     * The history of a terminal, and the log of a job, keep what is written there.
     * What looks like a secret is hidden, and the rest is shown.
     */
    public function renderThrowable(Throwable $e, OutputInterface $output): void
    {
        parent::renderThrowable($this->errors->redact($e), $output);
    }

    protected function doRunCommand(Command $command, InputInterface $input, OutputInterface $output): int
    {
        $code = parent::doRunCommand($command, $input, $output);

        if ($code !== Command::SUCCESS || !$input instanceof UnattendedInput || !$input->hasRefused()) {
            return $code;
        }

        // One that was given did not confirm this question.
        $options = array_filter(['yes', 'force'], static fn (string $option): bool => $command->getDefinition()->hasOption($option) && $input->getOption($option) === false);
        $how = $options === [] ? 'run it in a terminal' : 'confirm with --' . reset($options);
        ($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)
            ->writeln(sprintf('<error>Nobody can answer here, so the answer was no: %s.</error>', $how));

        return self::NOT_CONFIRMED;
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
