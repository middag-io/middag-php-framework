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
use Middag\Framework\Logging\Contract\ActorResolverInterface;
use Middag\Framework\Logging\Contract\OriginResolverInterface;
use Middag\Framework\Logging\NullActorResolver;
use Middag\Framework\Logging\NullOriginResolver;
use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use Middag\Framework\Observability\NullErrorReporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Each logging and observability port resolves to its OSS default, and an
 * adapter's binding replaces it. The secret redactor of the standalone logger
 * chain is covered by the standalone composition test (`portDefaults`), and
 * the profile collector is bound only when profiling is on.
 *
 * @internal
 */
#[CoversClass(FrameworkDefaults::class)]
final class LoggingPortsDefaultsTest extends TestCase
{
    /**
     * @param class-string $port
     * @param class-string $default
     */
    #[Test]
    #[DataProvider('ports')]
    public function thePortResolvesToItsOssDefault(string $port, string $default): void
    {
        $container = new ContainerBuilder();
        FrameworkDefaults::register($container);
        $container->findDefinition($port)->setPublic(true);

        self::assertSame($default, $container->findDefinition($port)->getClass());
        self::assertInstanceOf($default, $container->get($port));
    }

    /**
     * @param class-string $port
     */
    #[Test]
    #[DataProvider('ports')]
    public function anAdapterBindingReplacesTheDefault(string $port): void
    {
        $container = new ContainerBuilder();
        $container->register($port, stdClass::class);
        FrameworkDefaults::register($container);

        self::assertSame(stdClass::class, $container->findDefinition($port)->getClass());
    }

    /**
     * @return iterable<string, array{class-string, class-string}>
     */
    public static function ports(): iterable
    {
        yield 'actor' => [ActorResolverInterface::class, NullActorResolver::class];

        yield 'origin' => [OriginResolverInterface::class, NullOriginResolver::class];

        yield 'error reporter' => [ErrorReporterInterface::class, NullErrorReporter::class];
    }
}
