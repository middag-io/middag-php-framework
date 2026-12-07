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

use Middag\Framework\Bus\Worker\StopWorkerWhenIdleListener;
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

    protected function configure(): void
    {
        parent::configure();

        $this->addOption(self::STOP_WHEN_EMPTY, null, InputOption::VALUE_NONE, 'Stop the worker as soon as a round finds no message');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (true !== $input->getOption(self::STOP_WHEN_EMPTY)) {
            return parent::execute($input, $output);
        }

        $listener = new StopWorkerWhenIdleListener();
        $this->dispatcher->addSubscriber($listener);

        try {
            return parent::execute($input, $output);
        } finally {
            $this->dispatcher->removeSubscriber($listener);
        }
    }
}
