<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Security\Contract;

use Middag\Framework\Http\EventListener\RouteAccessListener;
use Symfony\Component\HttpFoundation\Request;

/**
 * The host's login policy, read on every request by the access gate listener
 * ({@see RouteAccessListener}).
 *
 * A host binds it when its own settings can require a login on a route the
 * framework sees as public (a site that forces login for every page), or when
 * it keeps the page to go back to after the login in its own store. Without a
 * bound policy the listener keeps its default behaviour.
 *
 * @api
 */
interface HostLoginPolicyInterface
{
    /**
     * Whether the host requires a login for this request although the gate
     * granted it. `true` answers as a login refusal.
     */
    public function loginRequired(Request $request): bool;

    /**
     * Remember where to go back after the login. Called instead of the
     * framework's own target path whenever a browser is sent to the login.
     */
    public function rememberTarget(Request $request): void;
}
