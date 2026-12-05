<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Logging;

use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Logging\Attribute\LogChannel;
use Middag\Framework\Logging\Contract\ActorResolverInterface;
use Middag\Framework\Logging\Contract\OriginResolverInterface;
use Middag\Framework\Logging\LoggerFactory;
use Middag\Framework\Logging\NullActorResolver;
use Middag\Framework\Logging\NullOriginResolver;
use Middag\Framework\Logging\Resolver\LogChannelBinder;
use Middag\Framework\Tests\Logging\Fixture\ChanneledService;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Middag\Framework\Tests\Fixture\Container\PublishForTestPass;

/**
 * #[LogChannel] binds a service's injected logger to its declared
 * (module, channel) tuple during discovery.
 *
 * @internal
 */
#[CoversClass(LogChannelBinder::class)]
#[CoversClass(LogChannel::class)]
#[CoversClass(FrameworkDefaults::class)]
final class LogChannelBinderTest extends TestCase
{
    public function testBindsTheChannelLoggerDeclaredByTheAttribute(): void
    {
        $container = new ContainerBuilder();
        $this->registerEnabledLoggerFactory($container);
        $definition = $container->autowire(ChanneledService::class, ChanneledService::class)->setPublic(true);

        LogChannelBinder::apply($container, $definition, new ReflectionClass(ChanneledService::class));
        PublishForTestPass::publish($container, ChanneledService::class);
        $container->compile();

        $service = $container->get(ChanneledService::class);
        self::assertInstanceOf(Logger::class, $service->logger);
        self::assertSame('reports/audit', $service->logger->getName());
    }

    public function testNoOpWhenClassHasNoAttribute(): void
    {
        $container = new ContainerBuilder();
        $this->registerEnabledLoggerFactory($container);
        $definition = new Definition(stdClass::class);

        LogChannelBinder::apply($container, $definition, new ReflectionClass(stdClass::class));

        self::assertSame([], $definition->getArguments());
    }

    public function testNoOpWhenLoggerFactoryIsNotRegistered(): void
    {
        $container = new ContainerBuilder();
        $definition = new Definition(ChanneledService::class);

        LogChannelBinder::apply($container, $definition, new ReflectionClass(ChanneledService::class));

        self::assertSame([], $definition->getArguments());
    }

    public function testWiredContainerBindsLoggingDefaults(): void
    {
        $container = new ContainerBuilder();
        FrameworkDefaults::register($container);
        PublishForTestPass::publish($container, LoggerFactory::class, ActorResolverInterface::class, OriginResolverInterface::class);
        $container->compile();

        self::assertInstanceOf(LoggerFactory::class, $container->get(LoggerFactory::class));
        self::assertInstanceOf(ActorResolverInterface::class, $container->get(ActorResolverInterface::class));
        self::assertInstanceOf(OriginResolverInterface::class, $container->get(OriginResolverInterface::class));
    }

    public function testNoOpWhenChannelledClassHasNoConstructor(): void
    {
        $container = new ContainerBuilder();
        $this->registerEnabledLoggerFactory($container);
        $service = new #[LogChannel('reports', 'audit')] class {};
        $definition = new Definition($service::class);

        LogChannelBinder::apply($container, $definition, new ReflectionClass($service));

        // No constructor → nothing to wire.
        self::assertSame([], $definition->getArguments());
    }

    public function testSkipsUntypedAndNonLoggerConstructorParams(): void
    {
        $container = new ContainerBuilder();
        $this->registerEnabledLoggerFactory($container);
        // First param has no type (not a ReflectionNamedType); second is typed
        // but not LoggerInterface — both are skipped, so no argument is bound.
        $service = new #[LogChannel('reports', 'audit')] class(null, 'x') {
            public function __construct($untyped, string $name) {}
        };
        $definition = new Definition($service::class);

        LogChannelBinder::apply($container, $definition, new ReflectionClass($service));

        self::assertSame([], $definition->getArguments());
    }

    private function registerEnabledLoggerFactory(ContainerBuilder $container): void
    {
        $container->register(LoggerFactory::class, LoggerFactory::class)
            ->setArguments([
                sys_get_temp_dir(),
                new Definition(NullActorResolver::class),
                new Definition(NullOriginResolver::class),
                true,
            ])
            ->setPublic(true);
    }
}
