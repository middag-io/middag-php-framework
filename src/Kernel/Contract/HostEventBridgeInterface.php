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

use Middag\Framework\Kernel\Manager\HookManager;

/**
 * Generic synchronous host event bridge.
 *
 * The public, stable OSS seam for synchronous in-process broadcast of named
 * host events. Events are keyed by a dot-separated name (e.g.
 * 'organization.created') and carry a positional payload array passed straight
 * to listeners — no event object required. Execution is synchronous and
 * in-process; listeners return nothing.
 *
 * Adapters implement this contract by exposing the host's native eventing; the
 * reference implementation is `MoodleHostEventBridge` in `middag-io/moodle`,
 * which delegates to {@see HookManager}. Listeners in downstream
 * packages register against this contract, so the adapter never has to import
 * them to wire them up.
 *
 * Unlike Symfony's event dispatcher and PSR-14, it takes a name instead of
 * an event object and a positional payload, its listeners return nothing,
 * nothing stops the propagation (no `stopPropagation()`), a lower priority
 * runs first with a default of 10, and an identical callable registered twice
 * runs twice (WordPress deduplicates identical callables, so an
 * implementation over native WordPress hooks inherits that).
 *
 * Typed object events go through Symfony's event dispatcher
 * (`Kernel\Container\EventDispatcherRegistrar`); filter and action hooks go
 * through {@see HookManager}, which threads a value through filters. The
 * framework ships no implementation of this contract.
 *
 * @api
 */
interface HostEventBridgeInterface
{
    /**
     * Dispatch a domain event.
     *
     * @param string  $eventName Dot-separated event name, e.g. 'organization.created'
     * @param mixed[] $payload   Positional arguments passed to listeners
     */
    public function dispatch(string $eventName, array $payload = []): void;

    /**
     * Register a listener for a domain event.
     *
     * @param string   $eventName Dot-separated event name
     * @param callable $listener  Callback to invoke when event is dispatched
     * @param int      $priority  Listener priority (lower = earlier)
     */
    public function listen(string $eventName, callable $listener, int $priority = 10): void;
}
