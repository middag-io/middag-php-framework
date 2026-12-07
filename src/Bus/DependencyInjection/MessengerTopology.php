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
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The compile-time reader of a composition's transports, for an adapter's
 * compiler pass that checks them (a host transport that needs a durable
 * failure transport, say). An adapter reads the topology here and never the
 * container parameters or the definition arguments the configurator writes,
 * whose shape may change in any release.
 *
 * {@see MessengerConfigurator::configure()} records the transports before the
 * compile in a build parameter, so the reader answers in every compiler pass
 * before `TYPE_AFTER_REMOVING`, the pass type in which the parameter is
 * removed ({@see DropTransportsParameterPass}, or Symfony's own build-parameter
 * pass). The reader fails closed: with a
 * transport receiver (`messenger.transport.<name>`, tagged
 * `messenger.receiver`) in the builder, a missing parameter, a transport with
 * no entry, or an entry without a non-empty DSN throws, and so does a read
 * after the parameter was removed. It returns an empty list only when the
 * builder has no transport.
 *
 * @api
 */
final class MessengerTopology
{
    private const string TRANSPORT_PREFIX = 'messenger.transport.';

    /** The scheduler's receivers, which Symfony registers and the configurator does not record. */
    private const string SCHEDULER_PREFIX = 'messenger.transport.scheduler_';

    private function __construct() {}

    /**
     * @return list<TransportDeclaration> in the order the composition declared them
     *
     * @throws LogicException when the builder has a transport receiver that the recorded topology does not describe, or the topology was already removed
     */
    public static function fromContainer(ContainerBuilder $container): array
    {
        $receivers = self::transportReceivers($container);

        if (!$container->hasParameter(MessengerConfigurator::TRANSPORTS_PARAMETER)) {
            if ($container->hasParameter(MessengerConfigurator::RECORDED_PARAMETER)) {
                throw new LogicException('The transports are read after the topology was removed: read them in a pass before TYPE_AFTER_REMOVING.');
            }

            if ([] !== $receivers) {
                throw new LogicException(\sprintf('The builder has the transport receivers "%s" but no recorded topology: configure them through %s::configure().', implode('", "', $receivers), MessengerConfigurator::class));
            }

            return [];
        }

        $metadata = $container->getParameter(MessengerConfigurator::TRANSPORTS_PARAMETER);
        $metadata = \is_array($metadata) ? $metadata : [];

        foreach ($receivers as $name) {
            $dsn = \is_array($metadata[$name] ?? null) ? ($metadata[$name]['dsn'] ?? null) : null;

            if (!\is_string($dsn) || '' === $dsn) {
                throw new LogicException(\sprintf('The transport "%s" has no DSN in the recorded topology.', $name));
            }
        }

        $declarations = [];

        foreach ($metadata as $name => $transport) {
            if (!\is_string($name) || !\is_array($transport)) {
                continue;
            }

            $dsn = $transport['dsn'] ?? null;

            if (!\is_string($dsn) || '' === $dsn) {
                throw new LogicException(\sprintf('The transport "%s" has no DSN in the recorded topology.', $name));
            }

            $declarations[] = new TransportDeclaration(
                $name,
                $dsn,
                \is_array($transport['options'] ?? null) ? $transport['options'] : [],
                \is_string($transport['serializer'] ?? null) ? $transport['serializer'] : TransportOptions::DEFAULT_SERIALIZER,
                \is_string($transport['failure_transport'] ?? null) ? $transport['failure_transport'] : null,
                true === ($transport['synchronous'] ?? false),
            );
        }

        return $declarations;
    }

    /**
     * The names of the transport receivers in the builder, scheduler receivers excluded.
     *
     * @return list<string>
     */
    private static function transportReceivers(ContainerBuilder $container): array
    {
        $names = [];

        foreach (array_keys($container->findTaggedServiceIds('messenger.receiver')) as $id) {
            if (str_starts_with($id, self::TRANSPORT_PREFIX) && !str_starts_with($id, self::SCHEDULER_PREFIX)) {
                $names[] = substr($id, \strlen(self::TRANSPORT_PREFIX));
            }
        }

        return $names;
    }
}
