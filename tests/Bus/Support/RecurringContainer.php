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
use Middag\Framework\Bus\DependencyInjection\MessengerAutoconfiguration;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Symfony\Component\Clock\ClockInterface as SymfonyClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A messenger container with `RecurringCommandPass` registered, a `MockClock`
 * and the schedule services public, so a test reads them.
 *
 * @internal
 */
final class RecurringContainer
{
    /**
     * @param list<class-string>                  $classes   command, handler and service classes
     * @param list<string>                        $publicIds extra ids to make public
     * @param null|Closure(ContainerBuilder):void $customize runs first in the customization of the bus container
     */
    public static function build(array $classes, string $now = '2026-12-04 02:59:00', array $publicIds = [], ?MessengerOptions $options = null, ?Closure $customize = null): ContainerBuilder
    {
        $ids = $publicIds;

        return BusContainer::build($classes, $options, static function (ContainerBuilder $container) use ($now, $ids, $customize): void {
            if ($customize instanceof Closure) {
                $customize($container);
            }

            $container->register(SymfonyClockInterface::class, MockClock::class)
                ->setArguments([$now, 'UTC'])
                ->setPublic(true);

            RecurringCommandPass::register($container);

            $container->addCompilerPass(new readonly class($ids) implements CompilerPassInterface {
                /** @param list<string> $ids */
                public function __construct(private array $ids) {}

                public function process(ContainerBuilder $container): void
                {
                    foreach ($container->getDefinitions() as $id => $definition) {
                        if (str_starts_with($id, 'middag.recurring_commands.') || str_starts_with($id, 'messenger.transport.scheduler_') || in_array($id, $this->ids, true)) {
                            $definition->setPublic(true);
                        }
                    }

                    foreach ($this->ids as $id) {
                        if ($container->hasAlias($id)) {
                            $container->getAlias($id)->setPublic(true);
                        }
                    }
                }
            }, PassConfig::TYPE_BEFORE_REMOVING);
        });
    }

    /**
     * A container that is registered and autoconfigured, with only the recurring pass.
     *
     * @param list<class-string> $classes
     * @param list<string>       $publicIds
     */
    public static function bare(array $classes, array $publicIds = []): ContainerBuilder
    {
        $container = new ContainerBuilder();

        foreach ($classes as $class) {
            $container->register($class, $class)->setAutoconfigured(true);
        }

        MessengerAutoconfiguration::register($container);
        RecurringCommandPass::register($container);

        $container->addCompilerPass(new readonly class($publicIds) implements CompilerPassInterface {
            /** @param list<string> $ids */
            public function __construct(private array $ids) {}

            public function process(ContainerBuilder $container): void
            {
                foreach ($container->getDefinitions() as $id => $definition) {
                    if (str_starts_with($id, 'middag.recurring_commands.') || in_array($id, $this->ids, true)) {
                        $definition->setPublic(true);
                    }
                }

                foreach ($this->ids as $id) {
                    if ($container->hasAlias($id)) {
                        $container->getAlias($id)->setPublic(true);
                    }
                }
            }
        }, PassConfig::TYPE_BEFORE_REMOVING);

        return $container;
    }
}
