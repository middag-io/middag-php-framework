<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\DependencyInjection;

use Middag\Framework\Observability\Contract\ProfileCollectorInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Puts the profiling middleware first on every bus when a
 * {@see ProfileCollectorInterface} is bound, and removes it otherwise (FW-008).
 *
 * It decides at compile time, before Symfony's `MessengerPass` reads the
 * `<bus>.middleware` parameters, so a collector bound by a module's `build()`
 * or a project's services file counts as one bound before
 * {@see MessengerConfigurator::configure()}, and a container without a
 * collector never holds a middleware that references a missing service.
 *
 * @internal
 */
final class ProfilingMiddlewarePass implements CompilerPassInterface
{
    /** Below {@see MessageRoutingPass} (10), above `MessengerPass` (0). */
    public const int PRIORITY = 5;

    public const string MIDDLEWARE = 'middag_profiling';

    public const string MIDDLEWARE_ID = 'messenger.middleware.' . self::MIDDLEWARE;

    public function process(ContainerBuilder $container): void
    {
        $profiling = $container->has(ProfileCollectorInterface::class) && $container->hasDefinition(self::MIDDLEWARE_ID);

        foreach (array_keys($container->findTaggedServiceIds('messenger.bus')) as $busId) {
            $parameter = $busId . '.middleware';

            if (!$container->hasParameter($parameter)) {
                continue;
            }

            $middleware = $container->getParameter($parameter);

            if (!is_array($middleware)) {
                continue;
            }

            $middleware = array_values(array_filter(
                $middleware,
                static fn (mixed $entry): bool => !is_array($entry) || ($entry['id'] ?? null) !== self::MIDDLEWARE,
            ));

            if ($profiling) {
                array_unshift($middleware, ['id' => self::MIDDLEWARE]);
            }

            $container->setParameter($parameter, $middleware);
        }

        if (!$profiling && $container->hasDefinition(self::MIDDLEWARE_ID)) {
            $container->removeDefinition(self::MIDDLEWARE_ID);
        }
    }
}
