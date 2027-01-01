<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Console;

use Middag\Framework\Bus\Contract\RecurringTurnInterface;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Bus\Schedule\RepeatedTurn;
use Middag\Framework\Bus\Schedule\TurnTakenException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Command\FailedMessagesRetryCommand;
use Throwable;

/**
 * Symfony's `messenger:failed:retry`, where a recurring command takes the turn of its
 * schedule, as `middag:recurring:run` does. Over a run that did not end it repeats
 * nothing, says so, and answers {@see RunRecurringCommand::ALREADY_RUNNING}; the message
 * stays in the failures as it was, and the ones after it in the same call wait too.
 *
 * With an id, no terminal and no `--force` it repeats nothing, and answers
 * {@see self::NOT_CONFIRMED}: Symfony asks what to do with the message, and takes
 * "retry" when nobody can answer.
 *
 * Every option and argument is Symfony's, and so is the constructor.
 *
 * @internal
 */
#[AsCommand(name: 'messenger:failed:retry', description: 'Retry one or more messages from the failure transport')]
final class RetryFailedMessagesCommand extends FailedMessagesRetryCommand
{
    /** The exit code when nobody could say what to do with the message, and nothing was done. */
    public const int NOT_CONFIRMED = 3;

    private ?RecurringCommandCatalog $catalog = null;

    private ?RecurringTurnInterface $turn = null;

    private ?EventDispatcherInterface $events = null;

    public function takeTurns(RecurringCommandCatalog $catalog, RecurringTurnInterface $turn, EventDispatcherInterface $events): void
    {
        $this->catalog = $catalog;
        $this->turn = $turn;
        $this->events = $events;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getArgument('id') !== [] && !$input->getOption('force') && !$input->isInteractive()) {
            $this->sayError($output, 'Nobody can answer here, so nothing was repeated: confirm with --force.');

            return self::NOT_CONFIRMED;
        }

        if (!$this->catalog instanceof RecurringCommandCatalog || !$this->turn instanceof RecurringTurnInterface || !$this->events instanceof EventDispatcherInterface) {
            return parent::execute($input, $output);
        }

        // The option is of Symfony 8.
        $turns = new RepeatedTurn($this->catalog, $this->turn, $input->hasOption('redispatch') && $input->getOption('redispatch'));
        $this->events->addSubscriber($turns);

        try {
            return parent::execute($input, $output);
        } catch (Throwable $taken) {
            // It comes from the listener, through the worker.
            if (!$taken instanceof TurnTakenException) {
                throw $taken;
            }

            $this->sayError($output, $taken->getMessage());

            return RunRecurringCommand::ALREADY_RUNNING;
        } finally {
            $this->events->removeSubscriber($turns);
            $turns->release();
        }
    }

    private function sayError(OutputInterface $output, string $why): void
    {
        ($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)->writeln(\sprintf('<error>%s</error>', OutputFormatter::escape($why)));
    }
}
