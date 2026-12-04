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
 * Builds the `middag.controller_locator` service locator that the controller
 * resolver reads: every non-abstract service tagged `controller.service_arguments`,
 * keyed by service id (the class name).
 *
 * The container the resolver sees is this locator and never the full
 * container, so a class that is not a tagged controller service cannot be
 * instantiated by it.
 *
 * It runs in `PassConfig::TYPE_BEFORE_OPTIMIZATION`, after autoconfiguration
 * has added the tag.
 *
 * @internal
 */
final class ControllerLocatorPass implements CompilerPassInterface
{
    /** The tag that marks a controller service. */
    public const string TAG = 'controller.service_arguments';

    /** The id of the locator the controller resolver receives. */
    public const string LOCATOR_ID = 'middag.controller_locator';

    public function process(ContainerBuilder $container): void
    {
        $controllers = [];

        foreach (array_keys($container->findTaggedServiceIds(self::TAG)) as $id) {
            if ($container->hasDefinition($id) && $container->getDefinition($id)->isAbstract()) {
                continue;
            }

            $controllers[$id] = new Reference($id);
        }

        $container->setAlias(self::LOCATOR_ID, (string) ServiceLocatorTagPass::register($container, $controllers));
    }
}
