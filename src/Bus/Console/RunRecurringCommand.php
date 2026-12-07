<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Console;

use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * `middag:recurring:run <recurring>`: builds one `#[RecurringCommand]` from its
 * catalog entry and handles it now, in this process, as Moodle's
 * `scheduled_task.php --execute` runs a task (FW-008, Scheduler). The command
 * is named by its class, or by its short class name when that is unique in
 * the catalog. The message is dispatched with a `ReceivedStamp`, so it is
 * handled here and never sent to a transport; its schedule and the scheduler's
 * state do not change.
 *
 * @api
 */
#[AsCommand(name: self::NAME, description: 'Run a recurring command now, in this process')]
final class RunRecurringCommand extends Command
{
    public const string NAME = 'middag:recurring:run';

    /** The argument that names the recurring command. */
    public const string ARGUMENT = 'recurring';

    /** The transport name of the `ReceivedStamp`. */
    public const string RECEIVED_FROM = 'middag.recurring_run';

    public function __construct(
        private readonly RecurringCommandCatalog $catalog,
        private readonly MessageBusInterface $bus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        // Not "command": the console application reserves that argument for the command name.
        $this->addArgument(self::ARGUMENT, InputArgument::REQUIRED, 'The class of the recurring command, or its short class name');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = (string) $input->getArgument(self::ARGUMENT);
        $matches = $this->find($name);

        if ([] === $matches) {
            $output->writeln(\sprintf('<error>No recurring command "%s". Known: %s.</error>', $name, implode(', ', array_map(static fn (RecurringCommandDeclaration $d): string => $d->commandClass, $this->catalog->all())) ?: 'none'));

            return Command::FAILURE;
        }

        if (\count($matches) > 1) {
            $output->writeln(\sprintf('<error>"%s" names more than one recurring command: %s. Give the class.</error>', $name, implode(', ', array_map(static fn (RecurringCommandDeclaration $d): string => $d->commandClass, $matches))));

            return Command::FAILURE;
        }

        $declaration = $matches[0];
        $this->bus->dispatch($declaration->createCommand(), [new ReceivedStamp(self::RECEIVED_FROM)]);
        $output->writeln(\sprintf('Ran %s.', $declaration->commandClass));

        return Command::SUCCESS;
    }

    /**
     * @return list<RecurringCommandDeclaration>
     */
    private function find(string $name): array
    {
        $name = ltrim($name, '\\');
        $byClass = [];
        $byShortName = [];

        foreach ($this->catalog->all() as $declaration) {
            if (0 === strcasecmp($declaration->commandClass, $name)) {
                $byClass[$declaration->commandClass] = $declaration;
            }

            $position = strrpos($declaration->commandClass, '\\');
            $short = false === $position ? $declaration->commandClass : substr($declaration->commandClass, $position + 1);

            if (0 === strcasecmp($short, $name)) {
                $byShortName[$declaration->commandClass] = $declaration;
            }
        }

        return array_values([] !== $byClass ? $byClass : $byShortName);
    }
}
