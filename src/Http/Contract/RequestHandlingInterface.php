<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Contract;

use Symfony\Component\HttpFoundation\Request;

/**
 * Role: the kernel request lifecycle. The kernel's `ControllerLifecycleListener`
 * hands the dispatched Request (setRequest()); for a {@see ControllerInterface}
 * it then calls preHandle(), on `kernel.controller` at priority 96: after the
 * access gate has checked login and forwarded the `#[Auth]` flags, before the
 * route middleware, the argument resolution and the action. Until the access
 * lot, a capability declared by `#[Auth]` is checked by the host's controller
 * base in preHandle(); that lot moves the check into the gate and removes
 * preHandle() and its call together. handle() is a host page-controller entry
 * point that the kernel never calls.
 *
 * Segregated from {@see ControllerInterface} so this is the piece an adapter
 * opts OUT of when its dispatch model is not the kernel's single
 * request → handle() cycle (e.g. WordPress REST registers N routes, each with
 * its own callback + permission_callback, driven by WP_REST_Request). Such an
 * adapter can still be {@see ContainerAwareInterface} without faking this role.
 *
 * @api
 */
interface RequestHandlingInterface
{
    public function setRequest(Request $request): void;

    public function preHandle(): void;

    public function handle(): void;
}
