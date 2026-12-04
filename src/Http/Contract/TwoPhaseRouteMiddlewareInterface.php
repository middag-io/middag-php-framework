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
use Symfony\Component\HttpFoundation\Response;

/**
 * Per-route middleware in two phases over kernel events. Not an onion: there is
 * no `$next` callable.
 *
 * The first phase runs on `kernel.controller`, after the access gate and before
 * the action's arguments are resolved. The second runs on `kernel.response`,
 * error responses included.
 *
 * @api
 */
interface TwoPhaseRouteMiddlewareInterface
{
    /**
     * Runs before the arguments are resolved. A returned Response refuses the
     * request: the action never runs and no later middleware runs.
     */
    public function before(Request $request): ?Response;

    /**
     * Runs on `kernel.response`. Returns the same Response or a replacement.
     */
    public function after(Request $request, Response $response): Response;
}
