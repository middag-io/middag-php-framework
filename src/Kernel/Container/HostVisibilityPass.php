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

use Middag\Framework\Kernel\Facade\FacadeSwapPass;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The one place that makes services public for a host: the ids tagged
 * `middag.host_entry`, the ids listed in the constructor (Symfony aliases
 * carry no tags, so an alias a host reads by id is listed here) and the
 * facade accessors that {@see FacadeSwapPass} registered (the `accessor`
 * attribute of their `middag.facade_accessor` tag, or the tagged id itself).
 * A listed id that is not registered is skipped: a host entry exists only
 * when its service does.
 *
 * It runs after {@see FacadeSwapPass}, which only tags, and before the
 * decoration, so a decorated accessor keeps the public flag of its alias.
 * `FacadeSwapPass::register()` registers both passes, in that order;
 * `KernelPasses::register()` does the same with its list of host entry ids.
 *
 * @api
 */
final class HostVisibilityPass implements CompilerPassInterface
{
    /** The tag that marks a service a host reads by id. */
    public const string HOST_ENTRY_TAG = 'middag.host_entry';

    /** The pass priority in TYPE_BEFORE_OPTIMIZATION: after the module passes (0) and FacadeSwapPass (-8), before the services resetter (-32). */
    public const int PRIORITY = -16;

    /**
     * @param list<string> $hostEntryIds ids (aliases or definitions) a host reads by id
     */
    public function __construct(
        private readonly array $hostEntryIds = [],
    ) {}

    public function process(ContainerBuilder $container): void
    {
        foreach ($this->hostEntryIds as $id) {
            $this->publish($container, $id);
        }

        foreach (array_keys($container->findTaggedServiceIds(self::HOST_ENTRY_TAG)) as $id) {
            $this->publish($container, $id);
        }

        foreach ($container->findTaggedServiceIds(FacadeSwapPass::TAG) as $id => $tags) {
            foreach ($tags as $attributes) {
                $accessor = $attributes['accessor'] ?? $id;
                $this->publish($container, is_string($accessor) ? $accessor : $id);
            }
        }
    }

    private function publish(ContainerBuilder $container, string $id): void
    {
        if ($container->hasAlias($id)) {
            $container->getAlias($id)->setPublic(true);
        } elseif ($container->hasDefinition($id)) {
            $container->getDefinition($id)->setPublic(true);
        }
    }
}
