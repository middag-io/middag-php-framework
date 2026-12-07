<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture\UserContext\Throwing;

use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Tests\Bus\Fixture\UserContext\ThrowingUserContextResolver;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Binds the resolver class a test names, in build().
 *
 * @internal
 */
final class ThrowingResolverModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'throwing_resolver';

    /** @var null|class-string<UserContextResolverInterface> */
    public static ?string $resolver = null;

    public function build(ContainerBuilder $container): void
    {
        $container->register(UserContextResolverInterface::class, self::$resolver ?? ThrowingUserContextResolver::class);
    }
}
