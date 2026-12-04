<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Worker;

use LogicException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\EventListener\StopWorkerOnFailureLimitListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMemoryLimitListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Worker;
use Throwable;

/**
 * Builds Symfony's {@see Worker} where Symfony's console command cannot be
 * called: a host tick, a `cli/worker.php` script, a test (FW-008, The worker).
 *
 * Same `Worker`, same listeners, nothing added to its behaviour. The retry and
 * failure listeners are subscribed on the shared dispatcher by the definitions;
 * this factory adds, per run, the ones whose state belongs to one run (services
 * reset, limits, idle stop) and removes them again in a `finally`. Each call
 * builds a new `Worker`, because `stop()` is final for an instance.
 *
 * The time limit is the `time_limit` option of `Worker::run()`, which both
 * supported Symfony lines have; `StopWorkerOnTimeLimitListener` is deprecated on
 * 8.1 and never loaded here.
 *
 * @api
 */
final readonly class WorkerFactory
{
    /**
     * @param null|EventSubscriberInterface $resetServicesListener Symfony's `ResetServicesListener`, added per run
     * @param null|ContainerInterface       $receivers             `messenger.receiver_locator`, for {@see self::receivers()}
     * @param null|bool                     $pcntl                 @internal forces the pcntl availability check, for tests
     */
    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private MessageBusInterface $bus,
        private ?EventSubscriberInterface $resetServicesListener = null,
        private ?ContainerInterface $receivers = null,
        private ?LoggerInterface $logger = null,
        private ClockInterface $clock = new Clock(),
        private ?bool $pcntl = null,
    ) {}

    /**
     * A new Worker over `$receivers`, on the shared dispatcher. The per-run
     * listeners and signal handlers are added by {@see self::run()}.
     *
     * @param array<string, ReceiverInterface> $receivers by transport name
     */
    public function create(array $receivers, WorkerRunOptions $options): Worker
    {
        if ($receivers === []) {
            throw new LogicException('A worker needs at least one receiver.');
        }

        return new Worker($receivers, $this->bus, $this->dispatcher, $this->logger, null, $this->clock);
    }

    /**
     * {@see self::create()} followed by `Worker::run()`, with the per-run
     * listeners and signal handlers in place only for the duration of the call.
     *
     * @param array<string, ReceiverInterface> $receivers by transport name
     */
    public function run(array $receivers, WorkerRunOptions $options): void
    {
        if ($options->signals !== [] && !($this->pcntl ?? function_exists('pcntl_signal'))) {
            throw new LogicException('WorkerRunOptions::$signals needs the pcntl extension.');
        }

        $worker = $this->create($receivers, $options);
        $listeners = $this->listeners($options);

        foreach ($listeners as $listener) {
            $this->dispatcher->addSubscriber($listener);
        }

        $restoreSignals = $options->signals === [] ? static function (): void {} : $this->installSignals($worker, $options->signals);

        try {
            $worker->run($options->toRunOptions());
        } finally {
            $restoreSignals();

            foreach ($listeners as $listener) {
                $this->dispatcher->removeSubscriber($listener);
            }
        }
    }

    /**
     * Receivers resolved from `messenger.receiver_locator`, by transport name.
     *
     * @return array<string, ReceiverInterface>
     */
    public function receivers(string ...$names): array
    {
        if (!$this->receivers instanceof ContainerInterface) {
            throw new LogicException('This factory has no receiver locator.');
        }

        $resolved = [];

        foreach ($names as $name) {
            if (!$this->receivers->has($name)) {
                throw new LogicException(sprintf('No receiver is registered under the name "%s".', $name));
            }

            $resolved[$name] = $this->receivers->get($name);
        }

        return $resolved;
    }

    /**
     * @return list<EventSubscriberInterface>
     */
    private function listeners(WorkerRunOptions $options): array
    {
        $listeners = [];

        if ($this->resetServicesListener instanceof EventSubscriberInterface) {
            $listeners[] = $this->resetServicesListener;
        }

        if ($options->messageLimit !== null) {
            $listeners[] = new StopWorkerOnMessageLimitListener($options->messageLimit, $this->logger);
        }

        if ($options->memoryLimit !== null) {
            $listeners[] = new StopWorkerOnMemoryLimitListener($options->memoryLimit, $this->logger);
        }

        if ($options->failureLimit !== null) {
            $listeners[] = new StopWorkerOnFailureLimitListener($options->failureLimit, $this->logger);
        }

        if ($options->stopWhenIdle) {
            $listeners[] = new StopWorkerWhenIdleListener();
        }

        return $listeners;
    }

    /**
     * @param list<int> $signals
     *
     * @return callable():void restores the previous handlers
     */
    private function installSignals(Worker $worker, array $signals): callable
    {
        $previousAsync = pcntl_async_signals();
        $previous = [];

        pcntl_async_signals(true);

        try {
            foreach ($signals as $signal) {
                $previous[$signal] = pcntl_signal_get_handler($signal);
                pcntl_signal($signal, static function () use ($worker): void {
                    $worker->stop();
                });
            }
        } catch (Throwable $throwable) {
            self::restore($previous, $previousAsync);

            throw $throwable;
        }

        return static function () use ($previous, $previousAsync): void {
            self::restore($previous, $previousAsync);
        };
    }

    /**
     * @param array<int, callable|int> $previous
     */
    private static function restore(array $previous, bool $async): void
    {
        foreach ($previous as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }

        pcntl_async_signals($async);
    }
}
