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

use LogicException;
use Middag\Framework\Bus\Transport\DurableFailureTransportFactoryInterface;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * The compile-time reader of the durable failure transports: whether a DSN is
 * one a {@see DurableFailureTransportFactoryInterface} answers to. A host
 * adapter's compiler pass asks it about the failure transport of each host
 * queue, so every adapter applies the same rule.
 *
 * It reads the factories registered with the tag `messenger.transport_factory`
 * whose class implements the interface, and asks each class for its scheme
 * without building it. A DSN whose scheme no such factory declares is not
 * durable, and neither is one that starts with a placeholder: the reader fails
 * closed. A declared scheme that is not `name://` throws, so a factory cannot
 * claim every DSN.
 *
 * @api
 */
final class DurableFailureTransports
{
    public const string FACTORY_TAG = 'messenger.transport_factory';

    private const string SCHEME_PATTERN = '#^[a-z][a-z0-9+.-]*://$#';

    private function __construct() {}

    /**
     * @throws LogicException when a durable factory declares a scheme that is not `name://`
     */
    public static function isDurable(ContainerBuilder $container, string $dsn): bool
    {
        foreach (self::schemes($container) as $scheme) {
            if (str_starts_with($dsn, $scheme)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The schemes the durable factories of the builder declare, sorted.
     *
     * @return list<string>
     *
     * @throws LogicException when a durable factory declares a scheme that is not `name://`
     */
    public static function schemes(ContainerBuilder $container): array
    {
        $schemes = [];

        foreach (array_keys($container->findTaggedServiceIds(self::FACTORY_TAG)) as $id) {
            $class = self::factoryClass($container, $id);

            if (null === $class) {
                continue;
            }

            $scheme = $class::durableScheme();

            if (1 !== preg_match(self::SCHEME_PATTERN, $scheme)) {
                throw new LogicException(\sprintf('The durable failure transport factory %s declares the scheme "%s"; a scheme is lowercase, starts with a letter and ends in "://".', $class, $scheme));
            }

            $schemes[$scheme] = true;
        }

        $schemes = array_keys($schemes);
        sort($schemes);

        return $schemes;
    }

    /**
     * @return null|class-string<DurableFailureTransportFactoryInterface<TransportInterface>>
     */
    private static function factoryClass(ContainerBuilder $container, string $id): ?string
    {
        $definition = $container->findDefinition($id);

        // Before the resolving pass, a child definition holds no class of its own.
        while (null === $definition->getClass() && $definition instanceof ChildDefinition && $container->hasDefinition($definition->getParent())) {
            $definition = $container->findDefinition($definition->getParent());
        }

        $class = $definition->getClass() ?? $id;
        $class = $container->getParameterBag()->resolveValue($class);

        if (!\is_string($class) || !class_exists($class) || !is_subclass_of($class, DurableFailureTransportFactoryInterface::class)) {
            return null;
        }

        return $class;
    }
}
