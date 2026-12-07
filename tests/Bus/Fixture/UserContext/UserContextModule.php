<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture\UserContext;

use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Kernel\Module\AbstractModule;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Binds a user context resolver in build(), after the composition configured the bus.
 *
 * @internal
 */
final class UserContextModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'user_context';

    public function build(ContainerBuilder $container): void
    {
        $container->register(UserContextResolverInterface::class, SettableUserContextResolver::class)
            ->setProperty('userId', 'module-user');
    }
}
