<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Container;

use Middag\Framework\Http\Middleware\AbstractRouteMiddleware;
use Middag\Framework\Kernel\Container\RouteMiddlewareLocatorPass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The locator `middag.route_middleware_locator` holds the services tagged
 * `middag.route_middleware`, by id and by class, built lazily.
 *
 * @internal
 */
#[CoversClass(RouteMiddlewareLocatorPass::class)]
final class RouteMiddlewareLocatorPassTest extends TestCase
{
    #[Test]
    public function taggedServicesAreReachableByIdAndByClass(): void
    {
        $container = new ContainerBuilder();
        $container->register('mw.by_id', LocatorPassMiddleware::class)->addTag(RouteMiddlewareLocatorPass::TAG);
        $container->register(LocatorPassOtherMiddleware::class)->addTag(RouteMiddlewareLocatorPass::TAG);
        $container->register('untagged', LocatorPassUntagged::class);
        $container->register('consumer', LocatorPassConsumer::class)
            ->setArguments([new Reference(RouteMiddlewareLocatorPass::LOCATOR_ID)])
            ->setPublic(true);
        $container->addCompilerPass(new RouteMiddlewareLocatorPass());
        $container->compile();

        $locator = $container->get('consumer')->locator;

        self::assertInstanceOf(LocatorPassMiddleware::class, $locator->get('mw.by_id'));
        self::assertInstanceOf(LocatorPassMiddleware::class, $locator->get(LocatorPassMiddleware::class));
        self::assertInstanceOf(LocatorPassOtherMiddleware::class, $locator->get(LocatorPassOtherMiddleware::class));
        self::assertFalse($locator->has('untagged'));
        self::assertFalse($locator->has(LocatorPassUntagged::class));
    }

    #[Test]
    public function withNoTaggedServiceTheLocatorIsEmptyAndThereIsNoNewFallback(): void
    {
        $container = new ContainerBuilder();
        $container->register('consumer', LocatorPassConsumer::class)
            ->setArguments([new Reference(RouteMiddlewareLocatorPass::LOCATOR_ID)])
            ->setPublic(true);
        $container->addCompilerPass(new RouteMiddlewareLocatorPass());
        $container->compile();

        self::assertFalse($container->get('consumer')->locator->has(LocatorPassMiddleware::class));
    }

    #[Test]
    public function abstractDefinitionsAreSkipped(): void
    {
        $container = new ContainerBuilder();
        $container->register('mw.abstract', LocatorPassMiddleware::class)->setAbstract(true)->addTag(RouteMiddlewareLocatorPass::TAG);
        $container->register('consumer', LocatorPassConsumer::class)
            ->setArguments([new Reference(RouteMiddlewareLocatorPass::LOCATOR_ID)])
            ->setPublic(true);
        $container->addCompilerPass(new RouteMiddlewareLocatorPass());
        $container->compile();

        self::assertFalse($container->get('consumer')->locator->has('mw.abstract'));
    }
}

/**
 * @internal
 */
final class LocatorPassMiddleware extends AbstractRouteMiddleware {}

/**
 * @internal
 */
final class LocatorPassOtherMiddleware extends AbstractRouteMiddleware {}

/**
 * @internal
 */
final class LocatorPassUntagged extends AbstractRouteMiddleware {}

/**
 * @internal
 */
final readonly class LocatorPassConsumer
{
    public function __construct(public ContainerInterface $locator) {}
}
