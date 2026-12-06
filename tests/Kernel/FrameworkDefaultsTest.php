<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel;

use DateTimeImmutable;
use Middag\Framework\Form\Contract\FormValidatorInterface;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Kernel\Manager\HookManager;
use Middag\Framework\Kernel\ServiceDiscovery;
use Middag\Framework\Logging\LoggerFactory;
use Middag\Framework\Persistence\Contract\EntityTypeRegistryInterface;
use Middag\Framework\Tests\Fixture\Container\PublishForTestPass;
use Middag\Framework\Tests\Logging\Fixture\ChanneledService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;
use stdClass;
use Symfony\Component\Clock\ClockInterface as SymfonyClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The framework's default bindings: present and public until the container
 * turns private, guarded against a host binding, the Symfony clock alias, the
 * host_entry tag on the host logger, the framework facades returned and the
 * `#[LogChannel]` wiring of discovered services.
 *
 * @internal
 */
#[CoversClass(FrameworkDefaults::class)]
final class FrameworkDefaultsTest extends TestCase
{
    #[Test]
    public function registersThePublicDefaultBindings(): void
    {
        $container = new ContainerBuilder();
        FrameworkDefaults::register($container);

        foreach ([ClockInterface::class, CacheInterface::class, FormValidatorInterface::class, MessageBusInterface::class, 'messenger.bus.default', EntityTypeRegistryInterface::class, LoggerFactory::class] as $id) {
            self::assertTrue($container->has($id), $id);
        }

        KernelPasses::register($container);
        PublishForTestPass::publish($container, 'messenger.bus.default', FormValidatorInterface::class);
        $container->compile();

        self::assertInstanceOf(MessageBusInterface::class, $container->get('messenger.bus.default'), 'the bus is a host entry: the visibility pass publishes it');
        self::assertInstanceOf(FormValidatorInterface::class, $container->get(FormValidatorInterface::class));
    }

    #[Test]
    public function aHostBindingIsKept(): void
    {
        $container = new ContainerBuilder();
        $container->register(ClockInterface::class, MockClock::class)->setPublic(true);

        FrameworkDefaults::register($container);
        PublishForTestPass::publish($container, ClockInterface::class);
        $container->compile();

        self::assertInstanceOf(MockClock::class, $container->get(ClockInterface::class));
    }

    #[Test]
    public function symfonysClockContractResolvesToTheBoundClock(): void
    {
        $container = new ContainerBuilder();
        FrameworkDefaults::register($container);
        PublishForTestPass::publish($container, ClockInterface::class, SymfonyClockInterface::class);
        $container->compile();

        self::assertSame($container->get(ClockInterface::class), $container->get(SymfonyClockInterface::class));
    }

    #[Test]
    public function aPsrOnlyClockGetsNoSymfonyAlias(): void
    {
        $clock = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-01-01');
            }
        };

        $container = new ContainerBuilder();
        $container->register(ClockInterface::class, $clock::class)->setPublic(true);
        FrameworkDefaults::register($container);

        self::assertFalse($container->has(SymfonyClockInterface::class));
    }

    #[Test]
    public function aHostLoggerBoundByAliasIsReadableByIdAfterTheCompile(): void
    {
        $container = new ContainerBuilder();
        $container->register('app.logger', NullLogger::class);
        $container->setAlias(LoggerInterface::class, 'app.logger');

        FrameworkDefaults::register($container);
        KernelPasses::register($container);
        PublishForTestPass::publish($container, LoggerInterface::class);
        $container->compile();

        self::assertTrue($container->has(LoggerInterface::class), 'the slot warning reads the logger by id');
        self::assertInstanceOf(NullLogger::class, $container->get(LoggerInterface::class));
    }

    #[Test]
    public function aHostLoggerDefinitionIsAHostEntryReadableByIdAfterTheCompile(): void
    {
        $container = new ContainerBuilder();
        $container->register(LoggerInterface::class, NullLogger::class);

        FrameworkDefaults::register($container);

        self::assertTrue($container->getDefinition(LoggerInterface::class)->hasTag(HostVisibilityPass::HOST_ENTRY_TAG));

        KernelPasses::register($container);
        $container->compile();

        self::assertTrue($container->has(LoggerInterface::class));
    }

    #[Test]
    public function theHookManagerIsBoundForEveryHostWithItsFacade(): void
    {
        $container = new ContainerBuilder();

        self::assertSame([HookFacade::class], FrameworkDefaults::register($container));
        self::assertSame(HookManager::class, $container->findDefinition(HookManagerInterface::class)->getClass());
    }

    #[Test]
    public function aHostHookManagerWinsOverTheDefault(): void
    {
        $container = new ContainerBuilder();
        $container->register(HookManagerInterface::class, stdClass::class);

        self::assertSame([HookFacade::class], FrameworkDefaults::register($container));
        self::assertSame(stdClass::class, $container->findDefinition(HookManagerInterface::class)->getClass());
    }

    #[Test]
    public function theDefaultHookManagerHandsNoFacadeOffTheDefaultSlot(): void
    {
        $container = new ContainerBuilder();

        self::assertSame([], FrameworkDefaults::register($container, [], false));
        self::assertTrue($container->has(HookManagerInterface::class));

        $bound = new ContainerBuilder();
        $bound->register(HookManagerInterface::class, HookManager::class);

        self::assertSame([HookFacade::class], FrameworkDefaults::register($bound, [], false), 'a hook manager the composition bound keeps the facade-base rules');
    }

    #[Test]
    public function aDiscoveredLogChannelIsWiredOnceTheLoggerFactoryIsBound(): void
    {
        $container = new ContainerBuilder();
        $definition = $container->register(ChanneledService::class, ChanneledService::class)
            ->setAutowired(true)
            ->addTag(ServiceDiscovery::LOG_CHANNEL_TAG);

        FrameworkDefaults::register($container);

        self::assertArrayHasKey('$logger', $definition->getArguments());
    }
}
