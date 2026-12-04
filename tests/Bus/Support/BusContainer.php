<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Support;

use Closure;
use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Kernel\Container\KernelPasses;
use ReflectionProperty;
use Symfony\Component\Clock\ClockInterface as SymfonyClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Worker;

/**
 * Builds a messenger container the way a host does: the definitions, the
 * configuration, the autoconfigured handler and message classes, then
 * `KernelPasses::register()` and the compile.
 *
 * @internal
 */
final class BusContainer
{
    /**
     * A builder that is registered but not compiled.
     *
     * @param list<class-string>                  $classes   handler and message classes, registered autoconfigured and autowired
     * @param null|Closure(ContainerBuilder):void $customize runs after the configurator and before `KernelPasses::register()`
     */
    public static function builder(array $classes = [], ?MessengerOptions $options = null, ?Closure $customize = null): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(SymfonyClockInterface::class, NativeClock::class);

        MessengerDefinitions::register($container);
        MessengerConfigurator::configure($container, $options ?? new MessengerOptions());

        foreach ($classes as $class) {
            $container->register($class, $class)->setAutoconfigured(true)->setAutowired(true);
        }

        if ($customize instanceof Closure) {
            $customize($container);
        }

        KernelPasses::register($container);

        return $container;
    }

    /**
     * A compiled container whose transports are public, so a test reads them.
     *
     * @param list<class-string>                  $classes
     * @param null|Closure(ContainerBuilder):void $customize
     */
    public static function build(array $classes = [], ?MessengerOptions $options = null, ?Closure $customize = null): ContainerBuilder
    {
        $container = self::builder($classes, $options, $customize);

        foreach ($container->getDefinitions() as $id => $definition) {
            if (str_starts_with($id, 'messenger.transport.')) {
                $definition->setPublic(true);
            }
        }

        $container->compile();

        return $container;
    }

    /**
     * The middleware classes of a bus, in order.
     *
     * @return list<class-string>
     */
    public static function stack(MessageBus $bus): array
    {
        $aggregate = (new ReflectionProperty(MessageBus::class, 'middlewareAggregate'))->getValue($bus);

        $classes = [];

        foreach ($aggregate->getIterator() as $middleware) {
            $classes[] = $middleware::class;
        }

        return $classes;
    }

    /**
     * Runs a real Symfony `Worker` over `$receivers` through the shared event
     * dispatcher until a receiver round finds nothing. The idle listener is the
     * test's own; it is removed again, also when the run throws.
     *
     * @param array<string, ReceiverInterface> $receivers by transport name
     */
    public static function drain(ContainerBuilder $container, array $receivers): void
    {
        $dispatcher = $container->get('event_dispatcher');
        $stopWhenIdle = static function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        };

        $dispatcher->addListener(WorkerRunningEvent::class, $stopWhenIdle);

        try {
            (new Worker($receivers, $container->get('messenger.bus.default'), $dispatcher))->run(['sleep' => 0]);
        } finally {
            $dispatcher->removeListener(WorkerRunningEvent::class, $stopWhenIdle);
        }
    }
}
