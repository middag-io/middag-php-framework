<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\App\Support;

use Middag\Framework\Http\Contract\AuthenticatorInterface;

/**
 * An authenticator for which no caller is logged in.
 *
 * @internal
 */
final class GuestAuthenticator implements AuthenticatorInterface
{
    public function login(int|string $userId, array $attributes = []): void {}

    public function logout(): void {}

    public function endAllSessions(int|string $userId, bool $keepCurrent = false): void {}

    public function check(): bool
    {
        return false;
    }

    public function id(): int|string|null
    {
        return null;
    }

    public function user(): ?array
    {
        return null;
    }

    public function loginPath(): string
    {
        return '/login';
    }
}
