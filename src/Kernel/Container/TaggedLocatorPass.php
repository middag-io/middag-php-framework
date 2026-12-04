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
 * Builds a service locator of the services that carry one tag, keyed by service
 * id (the class name), and exposes it under `$locatorId`.
 *
 * One instance per tag: the argument value resolvers for forms, form requests
 * and Inertia entry points each read their own locator, so none of them needs
 * the container. Services reach the locator whether they are shared or not: a
 * non-shared service is a new object on every `get()`.
 *
 * It runs in `PassConfig::TYPE_BEFORE_OPTIMIZATION`, after autoconfiguration
 * has added the tags.
 *
 * @internal
 */
final readonly class TaggedLocatorPass implements CompilerPassInterface
{
    public function __construct(
        private string $tag,
        private string $locatorId,
    ) {}

    public function process(ContainerBuilder $container): void
    {
        $services = [];

        foreach (array_keys($container->findTaggedServiceIds($this->tag)) as $id) {
            if ($container->hasDefinition($id) && $container->getDefinition($id)->isAbstract()) {
                continue;
            }

            $services[$id] = new Reference($id);
        }

        $container->setAlias($this->locatorId, (string) ServiceLocatorTagPass::register($container, $services));
    }
}
