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
 * Guaranteed by every implementation:
 *
 * - {@see init()} is idempotent: a second call in the same process boots
 *   nothing again;
 * - the adapter base keeps one kernel instance per `static::class`, so several
 *   product kernels live in one process without sharing a container (FW-016).
 *
 * Host-defined, stated by each adapter in its own documentation:
 *
 * - whether {@see init()} throws on a boot failure, or records the failure and
 *   returns;
 * - what {@see container()} does before {@see init()}: boot lazily, or throw
 *   (and which exception family);
 * - when {@see handle()} may be called in the host's request cycle.
 *
 * A consumer that needs one of the host-defined behaviours reads the adapter's
 * documentation, and does not rely on it through this interface.
 *
 * Both the Moodle and the WordPress adapters implement it (FW-024, host port).
 *
 * @api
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
