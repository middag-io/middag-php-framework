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

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Removes the build parameter {@see MessengerConfigurator::TRANSPORTS_PARAMETER}
 * once every compile-time reader has run. Symfony keeps an array build
 * parameter for placeholder resolution, so it would otherwise reach the
 * dumped container, and a DSN with a credential would be readable through
 * `getParameter()`. It runs last in `TYPE_AFTER_REMOVING`; a reader of
 * {@see MessengerTopology::fromContainer()} runs in an earlier pass.
 *
 * @internal
 */
final class DropTransportsParameterPass implements CompilerPassInterface
{
    /** Set when the parameter is gone, so a late read fails instead of seeing no transport. */
    public const string DROPPED_PARAMETER = 'middag.messenger.transports_dropped';

    /** The priority in `TYPE_AFTER_REMOVING`: after every other pass of that type. */
    public const int PRIORITY = -4096;

    public function process(ContainerBuilder $container): void
    {
        if ($container->hasParameter(MessengerConfigurator::TRANSPORTS_PARAMETER)) {
            $container->getParameterBag()->remove(MessengerConfigurator::TRANSPORTS_PARAMETER);
            $container->setParameter(self::DROPPED_PARAMETER, true);
        }
    }
}
