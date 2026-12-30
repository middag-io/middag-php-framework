<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Transport;

use Middag\Framework\Bus\Schedule\QueuedTurns;
use Middag\Framework\Bus\Schedule\ScheduleTurns;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\Messenger\SchedulerTransportFactory;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Symfony's {@see SchedulerTransportFactory} for an application with no host:
 * each `schedule://` has the turn and the state that the application gave.
 *
 * @implements TransportFactoryInterface<ScheduleTransport>
 *
 * @internal
 */
final readonly class ScheduleTransportFactory implements TransportFactoryInterface
{
    private SchedulerTransportFactory $names;

    public function __construct(
        private ContainerInterface $providers,
        private ClockInterface $clock,
        private ?ScheduleTurns $turns,
        private LoggerInterface $logger,
        private ?QueuedTurns $queued = null,
    ) {
        $this->names = new SchedulerTransportFactory($providers, $clock);
    }

    public function createTransport(#[SensitiveParameter] string $dsn, array $options, SerializerInterface $serializer): ScheduleTransport
    {
        // Symfony's own checks of the name.
        $this->names->createTransport($dsn, $options, $serializer);
        $name = (string) parse_url($dsn, PHP_URL_HOST);
        $provider = $this->providers->get($name);
        \assert($provider instanceof ScheduleProviderInterface);

        return new ScheduleTransport(new MessageGenerator($this->withTurns($name, $provider), $name, $this->clock), $name, $this->turns, $this->logger, $this->queued);
    }

    public function supports(#[SensitiveParameter] string $dsn, array $options): bool
    {
        return $this->names->supports($dsn, $options);
    }

    /**
     * One process at a time says what is due, what ran is remembered, and the
     * time lost gives one run. A provider of the application that has its own
     * lock or state keeps it.
     */
    private function withTurns(string $name, ScheduleProviderInterface $provider): ScheduleProviderInterface
    {
        return new readonly class($name, $provider, $this->turns) implements ScheduleProviderInterface {
            public function __construct(private string $name, private ScheduleProviderInterface $provider, private ?ScheduleTurns $turns) {}

            public function getSchedule(): Schedule
            {
                $schedule = $this->provider->getSchedule();

                if ($this->turns instanceof ScheduleTurns) {
                    $schedule->processOnlyLastMissedRun(true);

                    if (!$schedule->getLock() instanceof LockInterface) {
                        $schedule->lock($this->turns->checkpoint($this->name));
                    }

                    if (!$schedule->getState() instanceof CacheInterface) {
                        $schedule->stateful($this->turns->state());
                    }
                }

                return $schedule;
            }
        };
    }
}
