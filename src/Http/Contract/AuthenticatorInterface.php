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
     * @param array<string, mixed> $attributes optional profile data to keep alongside the id (name, email, capabilities, …)
     */
    public function login(int|string $userId, array $attributes = []): void;

    /**
     * Clear the authenticated session.
     */
    public function logout(): void;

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
