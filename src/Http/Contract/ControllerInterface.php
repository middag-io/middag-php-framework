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

/**
 * Public contract for a full page controller executed by the MIDDAG Kernel.
 *
 * Lifecycle, in guaranteed order: the container injects collaborators
 * (setContainer()); the access gate decides login and capability from the
 * action's `#[Auth]` (no flag reaches the controller); the route middleware
 * runs; the kernel hands the request (setRequest()); then the arguments and the
 * route-matched action method. handle() is a host page-controller entry point
 * that the kernel does not call directly: an adapter's page controller invokes
 * it from its own flow. Platform-specific capabilities (context levels,
 * sesskeys) are defined in host-specific controller interfaces.
 *
 * This is the composition of two segregated role interfaces
 * ({@see ContainerAwareInterface}, {@see RequestHandlingInterface}). It carries
 * no access flag and no access role: access is declared with `#[Auth]` and
 * decided by the gate. An adapter whose dispatch model does not match the
 * kernel's request lifecycle (e.g. a host REST stack) can implement only the
 * roles it supports instead of this full contract.
 *
 * @api
 */
interface ControllerInterface extends ContainerAwareInterface, RequestHandlingInterface {}
