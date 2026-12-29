<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Console\App\src;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Asks as any command does. The default of the question is a yes only when a test says so. */
#[AsCommand('orders:erase')]
final class EraseOrders extends Command
{
    public function __construct(private readonly Orders $orders)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('customer', InputArgument::REQUIRED)->addOption('yes', null, InputOption::VALUE_NONE);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $customer = $input->getArgument('customer');
        $question = "erase {$this->orders->count($customer)} orders of {$customer}?";

        if ($input->getOption('yes') || (new SymfonyStyle($input, $output))->confirm($question, getenv('CASE_DEFAULT') === 'yes')) {
            $this->orders->erase($customer);
        }

        return Command::SUCCESS;
    }
}
