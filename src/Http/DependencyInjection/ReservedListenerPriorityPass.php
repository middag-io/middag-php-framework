<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\DependencyInjection;

use LogicException;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Fails the compile when a listener outside the `Middag\Framework\` namespace
 * sits at priority 64 or above on `kernel.controller`.
 *
 * That range holds the access gate, the route middleware and the controller
 * lifecycle, whose order is fixed: gate, then route middleware, then
 * arguments. An adapter listener goes below it and runs after the gate.
 *
 * The namespace is matched with its separator, so `Middag\FrameworkX\` is
 * foreign. A class a component declares inside `Middag\Framework\` passes:
 * the component's code is trusted (FW-020, Threat model), and the pass guards
 * against configuration errors, not against the component.
 *
 * The pass does not read tags. It reads the `addListener` method calls that
 * `RegisterListenersPass` wrote on the `event_dispatcher` definition, which
 * already carry the resolved event name (a listener typed on `ControllerEvent`
 * and a tagged subscriber included). A listener added with `addListener()` at
 * runtime is outside the compiled container and not seen: this is a
 * compile-time guard, not a runtime guarantee.
 *
 * Register it in `PassConfig::TYPE_BEFORE_REMOVING` at priority -10, after
 * `RegisterListenersPass`.
 *
 * @internal
 */
final readonly class ReservedListenerPriorityPass implements CompilerPassInterface
{
    public const int RESERVED_FROM = 64;

    private const string OWN_NAMESPACE = 'Middag\Framework\\';

    public function __construct(
        private string $dispatcherId = 'event_dispatcher',
    ) {}

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition($this->dispatcherId)) {
            return;
        }

        foreach ($container->getDefinition($this->dispatcherId)->getMethodCalls() as [$method, $arguments]) {
            if ('addListener' !== $method) {
                continue;
            }

            $event = $arguments[0] ?? null;
            $priority = $arguments[2] ?? 0;

            if (!in_array($event, [KernelEvents::CONTROLLER, ControllerEvent::class], true)
                || !is_int($priority)
                || $priority < self::RESERVED_FROM) {
                continue;
            }

            $id = $this->serviceId($arguments[1] ?? null);

            if (null === $id) {
                throw new LogicException(sprintf(
                    'A listener with no service id is registered on "%s" at priority %d. Priority %d and above on that event is reserved for the framework (access gate, route middleware, controller lifecycle); register the listener as a service and use a priority below %d so the listener runs after the gate.',
                    KernelEvents::CONTROLLER,
                    $priority,
                    self::RESERVED_FROM,
                    self::RESERVED_FROM,
                ));
            }

            $class = $this->serviceClass($container, $id);

            if (null !== $class && str_starts_with($class, self::OWN_NAMESPACE)) {
                continue;
            }

            throw new LogicException(sprintf(
                'The listener service "%s" is registered on "%s" at priority %d. Priority %d and above on that event is reserved for the framework (access gate, route middleware, controller lifecycle); use a priority below %d so the listener runs after the gate.',
                $id,
                KernelEvents::CONTROLLER,
                $priority,
                self::RESERVED_FROM,
                self::RESERVED_FROM,
            ));
        }
    }

    private function serviceId(mixed $callable): ?string
    {
        $target = is_array($callable) ? ($callable[0] ?? null) : $callable;

        if ($target instanceof ServiceClosureArgument) {
            $values = $target->getValues();
            $target = $values[0] ?? null;
        }

        return $target instanceof Reference ? (string) $target : null;
    }

    private function serviceClass(ContainerBuilder $container, string $id): ?string
    {
        if (!$container->has($id)) {
            return null;
        }

        $class = $container->findDefinition($id)->getClass();

        if (null === $class) {
            return $id;
        }

        $resolved = $container->getParameterBag()->resolveValue($class);

        return is_string($resolved) ? ltrim($resolved, '\\') : null;
    }
}
