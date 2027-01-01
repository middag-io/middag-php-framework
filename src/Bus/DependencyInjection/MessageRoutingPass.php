<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\DependencyInjection;

use LogicException;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Contract\CommandInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Fails the compile, naming the class, when the routing of a message cannot
 * work (FW-008, Routing). Symfony fails later, on the first dispatch.
 *
 * It fails when:
 *
 * - a message tagged `messenger.message` (`#[AsMessage(transport:)]`) names a
 *   transport that is not configured;
 * - a message routed to a transport whose serializer is
 *   {@see CommandSerializer} does not implement {@see CommandInterface};
 * - a `scheduler.task` tag with `transports` names a transport whose serializer
 *   is `CommandSerializer`: what reaches that transport is a `ServiceCallMessage`
 *   or a `RunCommandMessage`, which the serializer refuses;
 * - a `messenger.receiver` that is not synchronous (`sync://`) has neither its
 *   own failure transport nor {@see MessengerOptions::$failureTransport}:
 *   without one the `Worker` rejects an unrecoverable message and it is lost.
 *
 * It reads the `messenger.message` tag the autoconfiguration adds, so it runs
 * below Symfony's autoconfiguration (priority 100); `KernelPasses::register()`
 * adds it at priority 10. It does nothing on a container with no
 * `messenger.receiver` tag and no `messenger.message` tag.
 *
 * @internal
 */
final class MessageRoutingPass implements CompilerPassInterface
{
    /** The pass priority in TYPE_BEFORE_OPTIMIZATION: below Symfony's autoconfiguration (100), above the module and component tag consumers (0). */
    public const int PRIORITY = 10;

    public function process(ContainerBuilder $container): void
    {
        $receivers = $this->receivers($container);

        // MessengerConfigurator writes the parameter as a map of transport
        // name => definition; the cast only restates that shape.
        /** @var array<string, mixed> $transportParameter */
        $transportParameter = $container->hasParameter(MessengerConfigurator::TRANSPORTS_PARAMETER)
            ? (array) $container->getParameter(MessengerConfigurator::TRANSPORTS_PARAMETER)
            : [];
        $globalFailure = $container->hasParameter(MessengerConfigurator::FAILURE_PARAMETER)
            ? $container->getParameter(MessengerConfigurator::FAILURE_PARAMETER)
            : null;

        $this->checkFailureTransports($receivers, $transportParameter, $globalFailure);
        $this->checkMessages($container, $receivers);
        $this->checkRoutes($container, $receivers);
        $this->checkTasks($container, $receivers);
    }

    /**
     * @return array<string, array{serializer: null|string, synchronous: bool, id: string, name: string}> by transport alias and by service id
     */
    private function receivers(ContainerBuilder $container): array
    {
        $receivers = [];

        foreach ($container->findTaggedServiceIds('messenger.receiver') as $id => $tags) {
            foreach ($tags as $tag) {
                $info = [
                    'serializer' => $this->serializerId($container, $id),
                    'synchronous' => ($tag['is_consumable'] ?? true) === false,
                    'id' => $id,
                    'name' => isset($tag['alias']) && is_string($tag['alias']) ? $tag['alias'] : $id,
                ];

                $receivers[$id] = $info;

                if (isset($tag['alias']) && is_string($tag['alias'])) {
                    $receivers[$tag['alias']] = $info;
                }
            }
        }

        return $receivers;
    }

    /**
     * The serializer a transport definition receives (the third argument of
     * `messenger.transport_factory::createTransport()`).
     */
    private function serializerId(ContainerBuilder $container, string $transportId): ?string
    {
        $arguments = $container->getDefinition($transportId)->getArguments();
        $serializer = $arguments[2] ?? $arguments['$serializer'] ?? null;

        return $serializer instanceof Reference ? (string) $serializer : null;
    }

    private function usesCommandSerializer(ContainerBuilder $container, ?string $serializerId): bool
    {
        if ($serializerId === null) {
            return false;
        }

        $seen = [];

        while ($container->hasAlias($serializerId) && !isset($seen[$serializerId])) {
            $seen[$serializerId] = true;
            $serializerId = (string) $container->getAlias($serializerId);
        }

        if (!$container->hasDefinition($serializerId)) {
            return false;
        }

        $class = $this->definitionClass($container, $container->getDefinition($serializerId));

        return $class !== null && is_a($class, CommandSerializer::class, true);
    }

    private function definitionClass(ContainerBuilder $container, Definition $definition): ?string
    {
        $class = $definition->getClass();

        return is_string($class) ? $container->getParameterBag()->resolveValue($class) : null;
    }

    /**
     * @param array<string, array{serializer: null|string, synchronous: bool, id: string, name: string}> $receivers
     * @param array<string, mixed>                                                                       $transportParameter
     */
    private function checkFailureTransports(array $receivers, array $transportParameter, mixed $globalFailure): void
    {
        $checked = [];

        foreach ($receivers as $receiver) {
            if (isset($checked[$receiver['id']]) || $receiver['synchronous']) {
                continue;
            }

            $checked[$receiver['id']] = true;
            $name = $receiver['name'];

            if (($transportParameter[$name]['failure_transport'] ?? null) !== null || is_string($globalFailure)) {
                continue;
            }

            throw new LogicException(sprintf(
                'The transport "%s" is not synchronous but has no failure transport: set MessengerOptions::$failureTransport or its own failureTransport, because without one the Worker rejects an unrecoverable message and it is lost.',
                $name,
            ));
        }
    }

    /**
     * @param array<string, array{serializer: null|string, synchronous: bool, id: string, name: string}> $receivers
     */
    private function checkMessages(ContainerBuilder $container, array $receivers): void
    {
        foreach ($container->findTaggedResourceIds(MessengerAutoconfiguration::MESSAGE_TAG, false) as $id => $tags) {
            $class = $this->definitionClass($container, $container->getDefinition($id)) ?? $id;

            foreach ($tags as $tag) {
                foreach ($this->names($tag['transports'] ?? null) as $transport) {
                    $this->checkRoute($container, $receivers, $class, $transport);
                }
            }
        }
    }

    /**
     * The extra routes of `MessengerOptions::$routing`: the transports exist
     * (the configurator checks that) and a routed class meets the contract.
     *
     * @param array<string, array{serializer: null|string, synchronous: bool, id: string, name: string}> $receivers
     */
    private function checkRoutes(ContainerBuilder $container, array $receivers): void
    {
        if (!$container->hasParameter(MessengerConfigurator::ROUTING_PARAMETER)) {
            return;
        }

        $routing = $container->getParameter(MessengerConfigurator::ROUTING_PARAMETER);

        foreach (is_array($routing) ? $routing : [] as $class => $transports) {
            if (!is_string($class) || !class_exists($class)) {
                continue;
            }

            foreach ($this->names($transports) as $transport) {
                $this->checkRoute($container, $receivers, $class, $transport);
            }
        }
    }

    /**
     * @param array<string, array{serializer: null|string, synchronous: bool, id: string, name: string}> $receivers
     */
    private function checkRoute(ContainerBuilder $container, array $receivers, string $class, string $transport): void
    {
        if (!isset($receivers[$transport])) {
            throw new LogicException(sprintf('The message "%s" is routed to the transport "%s", which is not configured.', $class, $transport));
        }

        if ($this->usesCommandSerializer($container, $receivers[$transport]['serializer']) && !is_a($class, CommandInterface::class, true)) {
            throw new LogicException(sprintf(
                'The message "%s" is routed to the transport "%s", whose serializer is %s, but it does not implement %s.',
                $class,
                $transport,
                CommandSerializer::class,
                CommandInterface::class,
            ));
        }
    }

    /**
     * @param array<string, array{serializer: null|string, synchronous: bool, id: string, name: string}> $receivers
     */
    private function checkTasks(ContainerBuilder $container, array $receivers): void
    {
        foreach ($container->findTaggedServiceIds('scheduler.task') as $id => $tags) {
            foreach ($tags as $tag) {
                foreach ($this->names($tag['transports'] ?? null) as $transport) {
                    if (isset($receivers[$transport]) && $this->usesCommandSerializer($container, $receivers[$transport]['serializer'])) {
                        throw new LogicException(sprintf(
                            'The scheduler task "%s" names the transport "%s", whose serializer is %s: what reaches it is a ServiceCallMessage or a RunCommandMessage, which that serializer refuses.',
                            $this->definitionClass($container, $container->getDefinition($id)) ?? $id,
                            $transport,
                            CommandSerializer::class,
                        ));
                    }
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private function names(mixed $transports): array
    {
        if ($transports === null || $transports === '') {
            return [];
        }

        return array_values(array_filter((array) $transports, is_string(...)));
    }
}
