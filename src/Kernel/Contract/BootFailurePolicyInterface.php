<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Contract;

use Middag\Framework\Kernel\Bootstrap\BootIsolateFailurePolicy;
use Throwable;

/**
 * Decides what happens when a module fails to start, in `register()` or in
 * `boot()`: to throw stops the start, and to return isolates the module.
 *
 * The default implementation (BootRethrowFailurePolicy) re-throws unconditionally.
 * {@see BootIsolateFailurePolicy} stops for a module of the application and
 * isolates the one of a third party. Another policy can be bound by the consumer
 * in its place.
 *
 * @api
 */
interface BootFailurePolicyInterface
{
    /**
     * Handle the failure of the given module, in `register()` or in `boot()`.
     *
     * Implementations may rethrow, log-and-continue, or apply tier-based logic.
     *
     * @throws Throwable when the policy decides to propagate the failure
     */
    public function handle(ModuleInterface $module, Throwable $e): void;
}
