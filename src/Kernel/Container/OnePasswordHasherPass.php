<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Container;

use LogicException;
use Middag\Framework\Security\UnicodePasswordHasher;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * Stops a container with two password hashers. An application that binds its own in
 * a compiler pass, after {@see UnicodePasswordHasher} was registered, would save a
 * password with one and check it with the other, and no error would say why.
 *
 * @internal
 */
final readonly class OnePasswordHasherPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->has(UnicodePasswordHasher::class) || !$container->has(PasswordHasherInterface::class)) {
            return;
        }

        if ($container->findDefinition(PasswordHasherInterface::class) !== $container->findDefinition(UnicodePasswordHasher::class)) {
            throw new LogicException(sprintf('The container has two password hashers: "%1$s" is not the service "%2$s". Bind your own before the defaults of the framework, or wrap it: give it to "%2$s", and make "%1$s" an alias of that.', PasswordHasherInterface::class, UnicodePasswordHasher::class));
        }
    }
}
