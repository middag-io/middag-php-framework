<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Support;

use Middag\Framework\Http\Contract\AuthenticatorInterface;

/**
 * An authenticator with a fixed answer, constructible by the container
 * (`new Definition(StubAuthenticator::class, [$authenticated])`), so a kernel
 * built through a definition binds a real authenticator and not a synthetic
 * one that the compile would drop.
 *
 * @internal
 */
final readonly class StubAuthenticator implements AuthenticatorInterface
{
    public function __construct(
        private bool $authenticated = false,
        private string $loginPath = '/login',
    ) {}

    public function login(int|string $userId, array $attributes = []): void {}

    public function logout(): void {}

    public function endAllSessions(int|string $userId, bool $keepCurrent = false): void {}

    public function check(): bool
    {
        return $this->authenticated;
    }

    public function id(): ?int
    {
        return $this->authenticated ? 1 : null;
    }

    public function user(): ?array
    {
        return $this->authenticated ? ['id' => 1, 'attributes' => []] : null;
    }

    public function loginPath(): string
    {
        return $this->loginPath;
    }
}
