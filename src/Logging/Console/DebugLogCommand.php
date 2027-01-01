<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging\Console;

use InvalidArgumentException;
use Middag\Framework\Logging\DebugSwitch;
use Middag\Framework\Logging\LoggerFactory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `middag:log:debug orders --minutes=30`: turns on the detailed log of one part,
 * for up to 60 minutes ({@see DebugSwitch}); `--off` turns it off before that.
 *
 * Registered only when `symfony/console` is installed.
 *
 * @internal
 */
#[AsCommand(name: self::NAME, description: 'Turn on the detailed log of one part, for up to 60 minutes')]
final class DebugLogCommand extends Command
{
    public const string NAME = 'middag:log:debug';

    /** The parameter that says whether the default logger of the container asks the switch, for the part `app`. */
    public const string APP_PARAMETER = 'middag.log.app_part';

    public function __construct(
        private readonly DebugSwitch $switch,
        private readonly ?LoggerFactory $channels = null,
        private readonly bool $appIsAPart = true,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('part', InputArgument::REQUIRED, 'The module of the channel, or "app" for the default logger of a standalone application')
            ->addOption('minutes', null, InputOption::VALUE_REQUIRED, 'For how long, from 1 to 60')
            ->addOption('off', null, InputOption::VALUE_NONE, 'Turn it off now');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $part = $input->getArgument('part');
        $part = is_string($part) ? $part : '';

        if (true === $input->getOption('off')) {
            $this->switch->turnOff($part);
            $output->writeln(sprintf('The detailed log of "%s" is off.', $part));

            return Command::SUCCESS;
        }

        if (DebugSwitch::APP === $part && !$this->appIsAPart) {
            $output->writeln('<error>The default logger of this application does not have a part of its own: the host, or the application, says its level. Name the module of a channel.</error>');

            return Command::INVALID;
        }

        $minutes = $input->getOption('minutes');

        if (!is_string($minutes) || !ctype_digit($minutes) || strlen($minutes) > 4) {
            $output->writeln('<error>Say for how long, from 1 to 60: --minutes=30.</error>');

            return Command::INVALID;
        }

        try {
            $until = $this->switch->turnOn($part, (int) $minutes * 60);
        } catch (InvalidArgumentException $invalidArgumentException) {
            $output->writeln(sprintf('<error>%s</error>', $invalidArgumentException->getMessage()));

            return Command::INVALID;
        }

        $output->writeln(sprintf('The detailed log of "%s" is on until %s.', $part, $until->format(DATE_ATOM)));

        if (DebugSwitch::APP !== $part && $this->channels instanceof LoggerFactory && !$this->channels->isEnabled()) {
            $output->writeln('<comment>No line will be written: the LoggerFactory of the container is the default one, which is disabled. Register yours, enabled.</comment>');
        }

        return Command::SUCCESS;
    }
}
