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

use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Bus\NullUserContextResolver;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Puts the user-context middleware on every bus, right before
 * `dispatch_after_current_bus`, and its frame half right after it, when a
 * {@see UserContextResolverInterface}
 * other than {@see NullUserContextResolver} is bound at compile time, and
 * removes it otherwise (FW-008, "Who stamps the user context").
 *
 * Like {@see ProfilingMiddlewarePass}, it decides before Symfony's
 * `MessengerPass` reads the `<bus>.middleware` parameters, so a resolver bound
 * by a module's `build()` or a project's services file counts. With the null
 * resolver the stamp would always be null, which a host reads as no stamp, so
 * the stack stays FrameworkBundle's.
 *
 * @internal
 */
final class UserContextMiddlewarePass implements CompilerPassInterface
{
    /** Below {@see MessageRoutingPass} (10), above `MessengerPass` (0); after {@see ProfilingMiddlewarePass}. */
    public const int PRIORITY = 4;

    public const string MIDDLEWARE = 'middag_user_context';

    public const string MIDDLEWARE_ID = 'messenger.middleware.' . self::MIDDLEWARE;

    public const string FRAME_MIDDLEWARE = 'middag_user_context_frame';

    public const string FRAME_MIDDLEWARE_ID = 'messenger.middleware.' . self::FRAME_MIDDLEWARE;

    public const string FRAME_ID = 'middag.bus.user_context_frame';

    public function process(ContainerBuilder $container): void
    {
        $enabled = $container->hasDefinition(self::MIDDLEWARE_ID) && $container->hasDefinition(self::FRAME_MIDDLEWARE_ID) && $this->hasResolver($container);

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
                static fn (mixed $entry): bool => !is_array($entry) || !in_array($entry['id'] ?? null, [self::MIDDLEWARE, self::FRAME_MIDDLEWARE], true),
            ));

            if ($enabled) {
                $middleware = $this->insert($middleware);
            }

            $container->setParameter($parameter, $middleware);
        }

        if (!$enabled) {
            foreach ([self::MIDDLEWARE_ID, self::FRAME_MIDDLEWARE_ID] as $id) {
                if ($container->hasDefinition($id)) {
                    $container->removeDefinition($id);
                }
            }
        }
    }

    /**
     * The stamping half right before `dispatch_after_current_bus` and the
     * frame half right after it, where a deferred envelope is handled; in a
     * stack without it, the two together where {@see self::position()} says.
     *
     * @param list<mixed> $middleware
     *
     * @return list<mixed>
     */
    private function insert(array $middleware): array
    {
        $position = $this->position($middleware);
        $next = $middleware[$position] ?? null;

        if (is_array($next) && 'dispatch_after_current_bus' === ($next['id'] ?? null)) {
            array_splice($middleware, $position, 1, [['id' => self::MIDDLEWARE], $next, ['id' => self::FRAME_MIDDLEWARE]]);

            return $middleware;
        }

        array_splice($middleware, $position, 0, [['id' => self::MIDDLEWARE], ['id' => self::FRAME_MIDDLEWARE]]);

        return $middleware;
    }

    private function hasResolver(ContainerBuilder $container): bool
    {
        if (!$container->has(UserContextResolverInterface::class)) {
            return false;
        }

        $class = $container->findDefinition(UserContextResolverInterface::class)->getClass();

        return null === $class || NullUserContextResolver::class !== $container->getParameterBag()->resolveValue($class);
    }

    /**
     * Right before `dispatch_after_current_bus`; in a stack without it, right
     * after `add_bus_name_stamp_middleware`, else first.
     *
     * @param list<mixed> $middleware
     */
    private function position(array $middleware): int
    {
        $after = 0;

        foreach ($middleware as $index => $entry) {
            $id = is_array($entry) ? ($entry['id'] ?? null) : null;

            if ('dispatch_after_current_bus' === $id) {
                return $index;
            }

            if ('add_bus_name_stamp_middleware' === $id) {
                $after = $index + 1;
            }
        }

        return $after;
    }
}
