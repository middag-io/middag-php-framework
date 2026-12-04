<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Container;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Builds the service locator `middag.route_middleware_locator` from the
 * services tagged `middag.route_middleware`.
 *
 * `RouteMiddlewareListener` resolves each class named by `#[Middleware]` from
 * this locator, so a route middleware is a container service with its own
 * dependencies and there is no zero-argument `new` fallback. A service is
 * reachable by its id and, when the id differs, by its class name.
 *
 * @internal
 */
final class RouteMiddlewareLocatorPass implements CompilerPassInterface
{
    public const string TAG = 'middag.route_middleware';

    public const string LOCATOR_ID = 'middag.route_middleware_locator';

    public function process(ContainerBuilder $container): void
    {
        $map = [];

        foreach (array_keys($container->findTaggedServiceIds(self::TAG)) as $id) {
            if ($container->hasDefinition($id) && $container->getDefinition($id)->isAbstract()) {
                continue;
            }

            $map[$id] = new Reference($id);
        }

        // A second key by class, so `#[Middleware(Foo::class)]` finds a service
        // registered under another id; an id that is already a key wins.
        foreach ($map as $id => $reference) {
            $class = $container->getDefinition($id)->getClass();

            if (is_string($class) && !isset($map[$class])) {
                $map[$class] = $reference;
            }
        }

        $locator = ServiceLocatorTagPass::register($container, $map);

        $container->setAlias(self::LOCATOR_ID, (string) $locator)->setPublic(false);
    }
}
