<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Contract;

/**
 * The standalone authentication primitive.
 *
 * Owns the *session state* of who is logged in — not credential verification.
 * The application verifies credentials against its own user store, then calls
 * {@see self::login()} with the resolved user id; this contract persists and
 * exposes that identity for the rest of the request (and the HttpKernel's
 * access gate). With an implementation bound, a route without `#[Auth]`
 * requires login; without one, such a route is public and a declared login
 * fails the boot, or answers 401 where the boot cannot see it (FW-020).
 *
 * @api
 */
interface AuthenticatorInterface
{
    /**
     * Establish an authenticated session for the given user id.
     *
     * @param array<string, mixed> $attributes optional profile data to keep alongside the id (name, email, …), for the screen; it grants no capability
     */
    public function login(int|string $userId, array $attributes = []): void;

    /**
     * Clear the authenticated session.
     */
    public function logout(): void;

    /**
     * End every session of the given person.
     *
     * From the next request on, no session of that person that existed before
     * the call is accepted, and no session of anybody else changes. With
     * `$keepCurrent`, and only when that person is the one of the current
     * request, the session that asks stays valid; for another person it
     * changes nothing. It ends sessions, not API tokens nor other credentials.
     *
     * An implementation that cannot end sessions throws, and never returns as
     * if it had ended them.
     */
    public function endAllSessions(int|string $userId, bool $keepCurrent = false): void;

    /**
     * Whether a user is currently authenticated.
     */
    public function check(): bool;

    /**
     * The authenticated user id, or null when no session is established.
     * An adapter whose ids are integers may narrow the return type to `?int`;
     * a parameter type cannot narrow, so `login()` takes `int|string` everywhere.
     */
    public function id(): int|string|null;

    /**
     * The stored session record (`id` + `attributes`), or null when unauthenticated.
     *
     * @return null|array<string, mixed>
     */
    public function user(): ?array;

    /**
     * Path the kernel redirects unauthenticated browser visits to.
     */
    public function loginPath(): string;
}
