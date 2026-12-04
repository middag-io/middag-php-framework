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

use Middag\Framework\Kernel\Contract\FacadeInterface;
use Middag\Framework\Kernel\Facade\FacadeSwapPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Adds the framework's compiler passes and the event dispatcher to any
 * `ContainerBuilder`, last before the compile: the facade swap and the
 * visibility pass ({@see FacadeSwapPass::register()}) and
 * {@see EventDispatcherRegistrar::register()}, which is idempotent.
 *
 * `ContainerFactory::build()` calls it. A host that builds its own
 * `ContainerBuilder` calls it too, once.
 *
 * @api
 */
final class KernelPasses
{
    /**
     * @param iterable<class-string<FacadeInterface>> $facadeClasses the facades whose accessors become swappable
     */
    public static function register(ContainerBuilder $container, iterable $facadeClasses = []): void
    {
        $facades = [];

        foreach ($facadeClasses as $facade) {
            $facades[] = $facade;
        }

        FacadeSwapPass::register($container, array_values(array_unique($facades)));
        EventDispatcherRegistrar::register($container);
    }
}
