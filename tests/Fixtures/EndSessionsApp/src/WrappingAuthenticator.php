<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\EndSessionsApp\src;

use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\AuthenticatorInterface;

/**
 * An authenticator of the application over the one of the library.
 *
 * @internal
 */
final readonly class WrappingAuthenticator implements AuthenticatorInterface
{
    public function __construct(private SessionAuthenticator $inner) {}

    public function login(int|string $userId, array $attributes = []): void
    {
        $this->inner->login($userId, $attributes);
    }

    public function logout(): void
    {
        $this->inner->logout();
    }

    public function endAllSessions(int|string $userId, bool $keepCurrent = false): void
    {
        $this->inner->endAllSessions($userId, $keepCurrent);
    }

    public function check(): bool
    {
        return $this->inner->check();
    }

    public function id(): int|string|null
    {
        return $this->inner->id();
    }

    public function user(): ?array
    {
        return $this->inner->user();
    }

    public function loginPath(): string
    {
        return $this->inner->loginPath();
    }
}
