<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Contract;

use Psr\Container\ContainerInterface;

/**
 * Lifecycle contract of a host kernel, the static entry the host calls (the
 * host entry of FW-016). It is not named `KernelInterface`, so it shares no
 * short name with `Symfony\Component\HttpKernel\KernelInterface`.
 *
 * Defines the four static entry points an adapter kernel exposes: {@see init()}
 * (boot services + load definitions), {@see handle()} (run the current request),
 * {@see container()} (the shared PSR-11 container for consumers that cannot rely
 * on constructor injection), and {@see dispatch()} (push an event through the
 * framework dispatcher).
 *
 * The framework ships no implementation of this interface: the Moodle and
 * WordPress adapters provide the concrete kernels. The standalone composition
 * (`Runtime\StandaloneApp`) does not implement it.
 * The contract pins the lifecycle a host kernel must satisfy.
 *
 * Public and documented, but its shape waits on a second implementation: it may
 * change in an incompatible way in a MINOR release (see API-STABILITY.md,
 * "Experimental types").
 *
 * @experimental
 */
interface HostKernelInterface
{
    /**
     * Initialize kernel services and load definitions.
     */
    public static function init(): void;

    /**
     * Execute the current request using the configured HTTP kernel/dispatcher.
     */
    public static function handle(): void;

    /**
     * Get the shared PSR-11 container instance.
     */
    public static function container(): ContainerInterface;

    /**
     * Dispatch an event through Symfony's event dispatcher, with the signature
     * of `Symfony\Contracts\EventDispatcher\EventDispatcherInterface::dispatch()`.
     *
     * An implementation calls
     * `EventDispatcherRegistrar::resolve(self::container())->dispatch($event, $eventName)`:
     * the event name defaults to the event class, a listener exception reaches
     * the caller unwrapped, and a container without the dispatcher fails with
     * the message of `resolve()`, which names the registrar.
     *
     * @return object the same event, after the listeners ran
     */
    public static function dispatch(object $event, ?string $eventName = null): object;
}
