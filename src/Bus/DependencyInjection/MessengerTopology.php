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

use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The compile-time reader of a composition's transports, for an adapter's
 * compiler pass that checks them (a host transport that needs a durable
 * failure transport, say). An adapter reads the topology here and never the
 * container parameters or the definition arguments the configurator writes,
 * whose shape may change in any release.
 *
 * {@see MessengerConfigurator::configure()} records the transports when it
 * runs, before the compile, so the reader answers in every compiler pass.
 * A builder the configurator never ran on has no transport.
 *
 * @api
 */
final class MessengerTopology
{
    private function __construct() {}

    /**
     * @return list<TransportDeclaration> in the order the composition declared them
     */
    public static function fromContainer(ContainerBuilder $container): array
    {
        if (!$container->hasParameter(MessengerConfigurator::TRANSPORTS_PARAMETER)) {
            return [];
        }

        $metadata = $container->getParameter(MessengerConfigurator::TRANSPORTS_PARAMETER);
        $declarations = [];

        foreach (\is_array($metadata) ? $metadata : [] as $name => $transport) {
            if (!\is_string($name) || !\is_array($transport)) {
                continue;
            }

            $declarations[] = new TransportDeclaration(
                $name,
                \is_string($transport['dsn'] ?? null) ? $transport['dsn'] : '',
                \is_array($transport['options'] ?? null) ? $transport['options'] : [],
                \is_string($transport['serializer'] ?? null) ? $transport['serializer'] : TransportOptions::DEFAULT_SERIALIZER,
                \is_string($transport['failure_transport'] ?? null) ? $transport['failure_transport'] : null,
                true === ($transport['synchronous'] ?? false),
            );
        }

        return $declarations;
    }
}
