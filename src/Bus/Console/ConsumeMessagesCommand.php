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

use Middag\Framework\Bus\DeliveryPolicies;
use Middag\Framework\Bus\Worker\KeepAlive;
use Middag\Framework\Bus\Worker\StopWorkerOnMaintenanceListener;
use Middag\Framework\Bus\Worker\StopWorkerWhenIdleListener;
use Middag\Framework\Kernel\Bootstrap\MaintenanceStop;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Command\ConsumeMessagesCommand as SymfonyConsumeMessagesCommand;
use Symfony\Component\Messenger\EventListener\ResetServicesListener;
use Symfony\Component\Messenger\RoutableMessageBus;
use Throwable;

/**
 * Symfony's `messenger:consume`, with the option `--stop-when-empty`: the
 * worker stops as soon as a round finds nothing to handle, so one call drains
 * the receivers and returns, as a cron or a host task wants (FW-008, The
 * worker).
 *
 * Where PHP has `pcntl`, a message in hand is kept while its work goes on: after
 * the first minute the worker renews it at each {@see KeepAlive::INTERVAL}
 * seconds. The option `--keepalive` of Symfony takes the place of it, and
 * `--keepalive=0` turns it off.
 *
 * Every other option and argument is Symfony's, and the constructor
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

    private ?DeliveryPolicies $policies = null;

    private ?KeepAlive $keepAlive = null;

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
        private readonly ?LoggerInterface $logger = null,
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

    /**
     * @internal the total time of each type, which ends the renewals
     */
    public function keepWithin(DeliveryPolicies $policies): void
    {
        $this->policies = $policies;
    }

    public function handleSignal(int $signal, false|int $previousExitCode = 0): false|int
    {
        // The alarm keeps a message alive; every other signal asks to stop.
        if (!\defined('SIGALRM') || \SIGALRM !== $signal) {
            $this->asked = true;

            return parent::handleSignal($signal, $previousExitCode);
        }

        if ($this->keepAlive?->goesOn() === false) {
            return false;
        }

        try {
            return parent::handleSignal($signal, $previousExitCode);
        } catch (Throwable $throwable) {
            // The signal comes in the middle of the work, which would receive the
            // exception as its own. The worker of Symfony 7.4.10 does not keep it.
            $this->logger?->warning('Keepalive request failed: {error}', ['error' => $throwable->getMessage(), 'exception' => $throwable]);

            return false;
        }
    }

    protected function configure(): void
    {
        parent::configure();

        $this->addOption(self::STOP_WHEN_EMPTY, null, InputOption::VALUE_NONE, 'Stop the worker as soon as a round finds no message');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->asked = false;

        // Started during a maintenance: it takes nothing. One that stays on waits
        // and leaves with 0 when the maintenance ends, so that who supervises it
        // starts it again with the code of now; leaving at once would look like a
        // crash. One that runs only until the queue is empty leaves at once.
        if ($this->maintenance?->active()) {
            if (true !== $input->getOption(self::STOP_WHEN_EMPTY)) {
                $this->wait($input, $output);
            }

            return self::SUCCESS;
        }

        $listeners = [];

        if ($this->maintenance instanceof MaintenanceStop) {
            $listeners[] = new StopWorkerOnMaintenanceListener($this->maintenance);
        }

        if (true === $input->getOption(self::STOP_WHEN_EMPTY)) {
            $listeners[] = new StopWorkerWhenIdleListener();
        }

        $this->keepAlive = $this->keepAlive($input);

        if ($this->keepAlive instanceof KeepAlive) {
            $listeners[] = $this->keepAlive;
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

            $this->keepAlive = null;
        }
    }

    private function keepAlive(InputInterface $input): ?KeepAlive
    {
        $application = $this->getApplication();

        if (!$application instanceof Application || $input->hasParameterOption('--keepalive')
            || !\defined('SIGALRM') || !in_array(\SIGALRM, $this->getSubscribedSignals(), true)) {
            return null;
        }

        $handler = pcntl_signal_get_handler(\SIGALRM);

        return new KeepAlive(static function (int $seconds) use ($application, $handler): void {
            if ($seconds > 0) {
                // The work before may have taken the signal for a limit of its own,
                // and this one would receive its exception.
                pcntl_async_signals(true);
                pcntl_signal(\SIGALRM, $handler);
            }

            $application->setAlarmInterval($seconds);
        }, $this->policies ?? new DeliveryPolicies());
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
