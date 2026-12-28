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

use Middag\Framework\Bus\Worker\StopWorkerOnMaintenanceListener;
use Middag\Framework\Bus\Worker\StopWorkerWhenIdleListener;
use Middag\Framework\Kernel\Bootstrap\MaintenanceStop;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Command\ConsumeMessagesCommand as SymfonyConsumeMessagesCommand;
use Symfony\Component\Messenger\EventListener\ResetServicesListener;
use Symfony\Component\Messenger\RoutableMessageBus;

/**
 * Symfony's `messenger:consume`, with the option `--stop-when-empty`: the
 * worker stops as soon as a round finds nothing to handle, so one call drains
 * the receivers and returns, as a cron or a host task wants (FW-008, The
 * worker). Every other option and argument is Symfony's, and the constructor
 * takes Symfony's arguments in Symfony's order, so a host that registers
 * Symfony's command under FrameworkBundle's id swaps the class only.
 *
 * @api
 */
#[AsCommand(name: 'messenger:consume', description: 'Consume messages')]
class ConsumeMessagesCommand extends SymfonyConsumeMessagesCommand
{
    public const string STOP_WHEN_EMPTY = 'stop-when-empty';

    private ?MaintenanceStop $maintenance = null;

    private bool $asked = false;

    /**
     * The arguments of Symfony's command, in its order.
     *
     * @param list<string>   $receiverNames
     * @param list<string>   $busIds
     * @param null|list<int> $signals
     */
    public function __construct(
        RoutableMessageBus $routableBus,
        ContainerInterface $receiverLocator,
        private readonly EventDispatcherInterface $dispatcher,
        ?LoggerInterface $logger = null,
        array $receiverNames = [],
        ?ResetServicesListener $resetServicesListener = null,
        array $busIds = [],
        ?ContainerInterface $rateLimiterLocator = null,
        ?array $signals = null,
    ) {
        parent::__construct($routableBus, $receiverLocator, $dispatcher, $logger, $receiverNames, $resetServicesListener, $busIds, $rateLimiterLocator, $signals);
    }

    /**
     * @internal the standalone composition gives it when the application has a maintenance gate
     */
    public function standDownDuring(MaintenanceStop $maintenance): void
    {
        $this->maintenance = $maintenance;
    }

    public function handleSignal(int $signal, false|int $previousExitCode = 0): false|int
    {
        // The alarm keeps a message alive; every other signal asks to stop.
        $this->asked = $this->asked || !\defined('SIGALRM') || \SIGALRM !== $signal;

        return parent::handleSignal($signal, $previousExitCode);
    }

    protected function configure(): void
    {
        parent::configure();

        $this->addOption(self::STOP_WHEN_EMPTY, null, InputOption::VALUE_NONE, 'Stop the worker as soon as a round finds no message');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->asked = false;

        // Started during a maintenance: it waits and takes nothing. When the
        // maintenance ends it leaves with 0, so that who supervises it starts it
        // again with the code of now. Leaving at once would look like a crash.
        if ($this->maintenance?->active()) {
            $this->wait($input, $output);

            return self::SUCCESS;
        }

        $listeners = [];

        if ($this->maintenance instanceof MaintenanceStop) {
            $listeners[] = new StopWorkerOnMaintenanceListener($this->maintenance);
        }

        if (true === $input->getOption(self::STOP_WHEN_EMPTY)) {
            $listeners[] = new StopWorkerWhenIdleListener();
        }

        foreach ($listeners as $listener) {
            $this->dispatcher->addSubscriber($listener);
        }

        try {
            return parent::execute($input, $output);
        } finally {
            foreach ($listeners as $listener) {
                $this->dispatcher->removeSubscriber($listener);
            }
        }
    }

    private function wait(InputInterface $input, OutputInterface $output): void
    {
        $output->writeln('<comment>The application is under maintenance: the worker waits and takes no message.</comment>');

        $limit = $input->getOption('time-limit');
        $end = is_numeric($limit) ? time() + (int) $limit : null;

        while (!$this->asked && (null === $end || time() < $end) && $this->maintenance?->active()) {
            sleep(1);
        }
    }
}
