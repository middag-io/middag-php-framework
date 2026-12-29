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
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

/**
 * Says what to do about a decorated service that `set()` gives ready after the
 * compile. Symfony refuses it too, and names only the two services. It is not let
 * through without its decorator, which may be a protection such as the one of
 * {@see OutsideTransactionPass}.
 *
 * It runs after every pass that may add a decorator or replace the service.
 *
 * @internal
 */
final class SyntheticDecorationPass implements CompilerPassInterface
{
    public const int PRIORITY = \PHP_INT_MIN;

    /**
     * @throws InvalidArgumentException when a decorated service is synthetic, or an alias of one that is
     */
    public function process(ContainerBuilder $container): void
    {
        $decorators = [];

        foreach ($container->getDefinitions() as $id => $definition) {
            $decorated = $definition->getDecoratedService()[0] ?? null;

            if ($decorated !== null && $container->has($decorated) && $container->findDefinition($decorated)->isSynthetic()) {
                $decorators[$decorated][] = $id;
            }
        }

        if ($decorators === []) {
            return;
        }

        $lines = [];

        foreach ($decorators as $decorated => $ids) {
            $name = $container->hasAlias($decorated) ? sprintf('"%s", an alias of "%s",', $decorated, $container->getAlias($decorated)) : sprintf('"%s"', $decorated);
            $lines[] = sprintf('The service %s is synthetic, so set() gives it only after the compile, and nothing can be put around it: "%s".', $name, implode('", "', $ids));
        }

        throw new InvalidArgumentException(implode("\n", $lines) . "\nRegister a definition with a class or with a factory in its place. The factory may return an object that already exists.");
    }
}
