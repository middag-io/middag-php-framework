<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture\UserContext\Sync;

use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Tests\Bus\Fixture\UserContext\UserContextHandlers;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Registers the handlers of the user-context messages in a composition.
 *
 * @internal
 */
final class UserContextHandlersModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'user_context_handlers';

    public function build(ContainerBuilder $container): void
    {
        $container->register(UserContextHandlers::class, UserContextHandlers::class)->setAutoconfigured(true);
    }
}
