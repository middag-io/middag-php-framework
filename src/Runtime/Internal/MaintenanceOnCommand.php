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

use DateTimeImmutable;
use Exception;
use Middag\Framework\Kernel\Bootstrap\FileMaintenanceGate;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Stop the application for maintenance, in the file of {@see FileMaintenanceGate}.
 *
 * @internal
 */
#[AsCommand(name: 'maintenance:on', description: 'Stop the application for maintenance')]
final class MaintenanceOnCommand extends Command
{
    public function __construct(
        private readonly FileMaintenanceGate $gate,
        private readonly ?LoggerInterface $logger = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Why the application stops');
        $this->addOption('until', null, InputOption::VALUE_REQUIRED, 'When it should be back, as "+30 minutes" or "2026-12-31T23:00:00-03:00"');
        $this->addOption('by', null, InputOption::VALUE_REQUIRED, 'Who asks, for the log; the account that runs the command when it is not given');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $by = $input->getOption('by');
        $by = \is_string($by) && '' !== $by ? $by : SystemAccount::name();

        $reason = $input->getOption('reason');
        $text = $input->getOption('until');

        try {
            $until = \is_string($text) && '' !== $text ? new DateTimeImmutable($text) : null;
        } catch (Exception) {
            $until = null;
        }

        if (!\is_string($reason) || '' === $reason || !$until instanceof DateTimeImmutable || $until->getTimestamp() <= time()) {
            $output->writeln('<error>Say why with --reason, and when it should be back with --until, a moment ahead.</error>');

            return self::INVALID;
        }

        $this->gate->declare($reason, $by, $until);
        // A warning, so the log of production has it.
        $this->logger?->warning('Maintenance declared by {by} until {until}: {reason}.', ['by' => $by, 'until' => $until->format(DATE_ATOM), 'reason' => $reason]);
        $output->writeln('The application is under maintenance.');

        return self::SUCCESS;
    }
}
