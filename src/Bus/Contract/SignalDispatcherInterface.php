<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Contract;

use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Signal dispatcher contract.
 *
 * The canonical publish-side entry point for dispatching signals
 * (domain events, integration events, reactive notifications).
 *
 * Any PHP object is a signal — no base class required.
 * Concrete implementations delegate to the host's native dispatch
 * (Symfony EventDispatcher, Moodle events, WordPress hooks) or to a
 * downstream signal/outbox implementation.
 *
 * It extends PSR-14's {@see EventDispatcherInterface} with the same
 * signature, so an implementation is a PSR-14 dispatcher (it honours
 * `StoppableEventInterface`) and any PSR-14 consumer accepts it.
 *
 * No OSS implementation ships in this framework: the product (a downstream
 * package or a host adapter) wires the dispatcher and binds this contract.
 * Standalone consumers should model side-effects via hooks + async commands
 * (see the demo) rather than relying on a bundled dispatcher.
 *
 * @api
 */
interface SignalDispatcherInterface extends EventDispatcherInterface
{
    /**
     * Dispatch a signal to all registered listeners (PSR-14 `dispatch()`).
     *
     * @template T of object
     *
     * @param T $signal any object — the signal to dispatch
     *
     * @return T the (potentially modified) signal after all listeners
     */
    public function dispatch(object $signal): object;
}
