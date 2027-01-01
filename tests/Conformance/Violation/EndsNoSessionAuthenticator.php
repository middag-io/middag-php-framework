<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Http\Contract\AuthenticatorInterface;

/**
 * Returns from `endAllSessions()` as if it had ended them.
 *
 * @internal
 */
final readonly class EndsNoSessionAuthenticator implements AuthenticatorInterface
{
    public function __construct(private AuthenticatorInterface $inner) {}

    public function login(int|string $userId, array $attributes = []): void
    {
        $this->inner->login($userId, $attributes);
    }

    public function logout(): void
    {
        $this->inner->logout();
    }

    public function endAllSessions(int|string $userId, bool $keepCurrent = false): void {}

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
