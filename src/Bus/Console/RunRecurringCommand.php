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
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * `middag:recurring:run <recurring>`: builds one `#[RecurringCommand]` from its
 * catalog entry and handles it now, in this process, as Moodle's
 * `scheduled_task.php --execute` runs a task (FW-008, Scheduler). The command
 * is named by its class, or by its short class name when that is unique in
 * the catalog. A class declared more than once needs the id of one declaration
 * too, `PruneCommand#1f2e3d4c`; the error lists them. The message is dispatched
 * with a `ReceivedStamp`, so it is handled here and never sent to a transport.
 *
 * It takes the turn of the schedule ({@see RecurringTurnInterface}): over a run
 * that did not end it does nothing, says so, and answers
 * {@see self::ALREADY_RUNNING}. The log says who asked: the `--by` option, or
 * the system account of the process. A name that is unknown
 * or not unique ends with 2.
 *
 * @api
 */
#[AsCommand(name: self::NAME, description: 'Run a recurring command now, in this process')]
final class RunRecurringCommand extends Command
{
    public const string NAME = 'middag:recurring:run';

    /** The argument that names the recurring command. */
    public const string ARGUMENT = 'recurring';

    /** The option that says who asked for the run. */
    public const string BY = 'by';

    /** The exit code when another run has the turn: this one did nothing. */
    public const int ALREADY_RUNNING = 3;

    /** The transport name of the `ReceivedStamp`. */
    public const string RECEIVED_FROM = 'middag.recurring_run';

    public function __construct(
        private readonly RecurringCommandCatalog $catalog,
        private readonly MessageBusInterface $bus,
        private readonly ?RecurringTurnInterface $turn = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        // Not "command": the console application reserves that argument for the command name.
        $this->addArgument(self::ARGUMENT, InputArgument::REQUIRED, 'The class of the recurring command, or its short class name, with #id when it is declared more than once');
        $this->addOption(self::BY, null, InputOption::VALUE_REQUIRED, 'Who asks for this run, for the log; the system account when it is not given');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = (string) $input->getArgument(self::ARGUMENT);
        $matches = $this->find($name);

        if ([] === $matches) {
            $output->writeln(\sprintf('<error>No recurring command "%s". Known: %s.</error>', $name, implode(', ', array_map(static fn (RecurringCommandDeclaration $d): string => $d->commandClass, $this->catalog->all())) ?: 'none'));

            return Command::INVALID;
        }

        if (\count($matches) > 1) {
            $output->writeln(\sprintf('<error>"%s" names more than one recurring command. Give one of these:</error>', OutputFormatter::escape($name)));

            foreach ($matches as $match) {
                $output->writeln('  ' . OutputFormatter::escape($this->describe($match)));
            }

            return Command::INVALID;
        }

        $declaration = $matches[0];
        $by = $input->getOption(self::BY);
        $by = \is_string($by) && '' !== $by ? $by : $this->account();
        $context = ['command' => $declaration->commandClass, 'id' => $declaration->id(), 'by' => $by];
        // A warning, so the log of production has it: who asked is kept.
        $work = function () use ($declaration, $context): void {
            $this->logger?->warning('The recurring command {command} ({id}) runs by hand, asked by {by}.', $context);
            $this->bus->dispatch($declaration->createCommand(), [new ReceivedStamp(self::RECEIVED_FROM)]);
        };

        if (!$this->turn instanceof RecurringTurnInterface) {
            $work();
        } elseif (!$this->turn->run($declaration, $work)) {
            $this->logger?->warning('The recurring command {command} ({id}), asked by {by}, did not run by hand: another run did not end.', $context);
            $output->writeln(\sprintf('<error>%s is already running, and was not run again. Try when that run ends.</error>', $declaration->commandClass));

            return self::ALREADY_RUNNING;
        }

        $output->writeln(OutputFormatter::escape(\sprintf('Ran %s, asked by %s.', $declaration->commandClass, $by)));

        return Command::SUCCESS;
    }

    private function account(): string
    {
        $entry = \function_exists('posix_geteuid') && \function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : false;

        return \is_array($entry) ? $entry['name'] : get_current_user();
    }

    private function describe(RecurringCommandDeclaration $declaration): string
    {
        return \sprintf(
            '%s#%s  %s, schedule "%s"%s',
            $declaration->commandClass,
            $declaration->id(),
            $declaration->cron ?? 'every ' . $declaration->frequency,
            $declaration->schedule,
            [] === $declaration->arguments ? '' : ', ' . json_encode($declaration->arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }

    /**
     * @return list<RecurringCommandDeclaration>
     */
    private function find(string $name): array
    {
        $id = strrchr($name, '#');
        $name = ltrim(false === $id ? $name : substr($name, 0, -\strlen($id)), '\\');
        $byClass = [];
        $byShortName = [];

        foreach ($this->catalog->all() as $declaration) {
            if (false !== $id && 0 !== strcasecmp('#' . $declaration->id(), $id)) {
                continue;
            }

            if (0 === strcasecmp($declaration->commandClass, $name)) {
                $byClass[$declaration->id()] = $declaration;
            }

            $position = strrpos($declaration->commandClass, '\\');
            $short = false === $position ? $declaration->commandClass : substr($declaration->commandClass, $position + 1);

            if (0 === strcasecmp($short, $name)) {
                $byShortName[$declaration->id()] = $declaration;
            }
        }

        return array_values([] !== $byClass ? $byClass : $byShortName);
    }
}
