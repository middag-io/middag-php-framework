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

use Middag\Framework\Kernel\Bootstrap\FileMaintenanceGate;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Lift the maintenance of the application, in the file of {@see FileMaintenanceGate}.
 *
 * @internal
 */
#[AsCommand(name: 'maintenance:off', description: 'Lift the maintenance of the application')]
final class MaintenanceOffCommand extends Command
{
    public function __construct(
        private readonly FileMaintenanceGate $gate,
        private readonly ?LoggerInterface $logger = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('by', null, InputOption::VALUE_REQUIRED, 'Who asks, for the log; the account that runs the command when it is not given');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $by = $input->getOption('by');
        $by = \is_string($by) && '' !== $by ? $by : SystemAccount::name();

        $this->gate->lift();
        $this->logger?->warning('Maintenance lifted by {by}.', ['by' => $by]);
        $output->writeln('The application is back.');

        return self::SUCCESS;
    }
}
