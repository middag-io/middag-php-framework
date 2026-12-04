<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Routing\Support;

use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Containers for the route loader tests: the loader registers no controller
 * (FW-019), so a test states which controllers are services.
 *
 * @internal
 */
final class ControllerServices
{
    /**
     * A builder in which each class is a service, as discovery registers it.
     *
     * @param class-string ...$classes
     */
    public static function builder(string ...$classes): ContainerBuilder
    {
        $container = new ContainerBuilder();

        foreach ($classes as $class) {
            $container->register($class, $class)->setAutowired(true)->setAutoconfigured(true)->setPublic(true);
        }

        return $container;
    }

    /**
     * A container that holds every class as a service (and builds none).
     */
    public static function everything(): ContainerInterface
    {
        return new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new RuntimeException('not used');
            }

            public function has(string $id): bool
            {
                return true;
            }
        };
    }
}
