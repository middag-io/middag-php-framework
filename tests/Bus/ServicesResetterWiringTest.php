<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus;

use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Tests\Bus\Fixture\ResettableCounter;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\DependencyInjection\ResettableServicePass;
use Symfony\Component\HttpKernel\DependencyInjection\ServicesResetter;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;
use Symfony\Component\Messenger\EventListener\ResetServicesListener;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Worker;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Services tagged `kernel.reset` are reset between messages with the resetter of
 * the installed Symfony line: `services_resetter` has that line's class, that
 * line's `ResettableServicePass` runs, and Symfony's `ResetServicesListener`
 * resets after a handled message and when the worker stops (FW-008, The worker).
 *
 * @internal
 */
#[CoversClass(MessengerDefinitions::class)]
final class ServicesResetterWiringTest extends TestCase
{
    #[Test]
    public function theResetterHasTheClassOfTheInstalledLine(): void
    {
        $expected = class_exists('Symfony\Component\DependencyInjection\ServicesResetter')
            ? 'Symfony\Component\DependencyInjection\ServicesResetter'
            : ServicesResetter::class;

        $container = BusContainer::builder();

        self::assertSame($expected, MessengerDefinitions::servicesResetterClass());
        self::assertSame($expected, $container->getDefinition('services_resetter')->getClass());
    }

    #[Test]
    public function theResettablePassOfTheInstalledLineIsRegistered(): void
    {
        $expected = class_exists('Symfony\Component\DependencyInjection\Compiler\ResettableServicePass')
            ? 'Symfony\Component\DependencyInjection\Compiler\ResettableServicePass'
            : ResettableServicePass::class;

        $container = BusContainer::builder();
        $passes = array_map(
            static fn (object $pass): string => $pass::class,
            $container->getCompilerPassConfig()->getBeforeOptimizationPasses(),
        );

        self::assertSame($expected, MessengerDefinitions::resettableServicePassClass());
        self::assertContains($expected, $passes);
    }

    #[Test]
    public function aKernelResetServiceIsResetByTheResetter(): void
    {
        $container = $this->container();

        $container->get('services_resetter')->reset();

        self::assertSame(1, $container->get(ResettableCounter::class)->resets);
    }

    #[Test]
    public function theListenerResetsAfterAHandledMessageButNotWhenIdle(): void
    {
        $container = $this->container();
        $listener = $container->get('messenger.listener.reset_services');
        self::assertInstanceOf(ResetServicesListener::class, $listener);

        $worker = new Worker([], new MessageBus(), $container->get('event_dispatcher'));

        $listener->resetServices(new WorkerRunningEvent($worker, true));
        self::assertSame(0, $container->get(ResettableCounter::class)->resets, 'an idle round resets nothing');

        $listener->resetServices(new WorkerRunningEvent($worker, false));
        self::assertSame(1, $container->get(ResettableCounter::class)->resets, 'a handled message resets');

        $listener->resetServicesAtStop(new WorkerStoppedEvent($worker));
        self::assertSame(2, $container->get(ResettableCounter::class)->resets, 'a stopped worker resets');
    }

    private function container(): ContainerBuilder
    {
        $container = BusContainer::build([], null, static function (ContainerBuilder $container): void {
            $container->register(ResettableCounter::class, ResettableCounter::class)
                ->addTag('kernel.reset', ['method' => 'reset'])
                ->setPublic(true);
            $container->getDefinition('services_resetter')->setPublic(true);
            $container->getDefinition('messenger.listener.reset_services')->setPublic(true);
        });

        self::assertInstanceOf(ResetInterface::class, $container->get('services_resetter'));

        // The resetter skips a service that was never built, so build it first.
        self::assertSame(0, $container->get(ResettableCounter::class)->resets);

        return $container;
    }
}
