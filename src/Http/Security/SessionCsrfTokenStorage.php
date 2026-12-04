<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Security;

use InvalidArgumentException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Security\Csrf\Exception\TokenNotFoundException;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * Keeps the CSRF tokens in the injected Symfony session, under
 * `<namespace>/<tokenId>`, the layout of Symfony's `SessionTokenStorage`.
 *
 * It needs no `RequestStack`: the session is the one the composition built, so
 * the first token opens it with the hardened storage options. Symfony's
 * `NativeSessionTokenStorage`, which opens a session with the PHP defaults, is
 * never used.
 *
 * The namespace is an option of the composition (`registerSession()`), `_csrf`
 * by default, so a host passes the key its product already uses without
 * changing a class.
 *
 * @api
 */
final readonly class SessionCsrfTokenStorage implements ClearableTokenStorageInterface
{
    public const string DEFAULT_NAMESPACE = '_csrf';

    public function __construct(
        private SessionInterface $session,
        private string $namespace = self::DEFAULT_NAMESPACE,
    ) {
        if ('' === $namespace) {
            throw new InvalidArgumentException('The CSRF session namespace cannot be empty.');
        }
    }

    public function getToken(string $tokenId): string
    {
        $this->start();

        if (!$this->session->has($this->key($tokenId))) {
            throw new TokenNotFoundException('The CSRF token with ID ' . $tokenId . ' does not exist.');
        }

        return (string) $this->session->get($this->key($tokenId));
    }

    public function setToken(string $tokenId, #[SensitiveParameter] string $token): void
    {
        $this->start();
        $this->session->set($this->key($tokenId), $token);
    }

    public function hasToken(string $tokenId): bool
    {
        $this->start();

        return $this->session->has($this->key($tokenId));
    }

    public function removeToken(string $tokenId): ?string
    {
        $this->start();

        $value = $this->session->remove($this->key($tokenId));

        return null === $value ? null : (string) $value;
    }

    /**
     * Removes every key under the namespace and nothing else.
     */
    public function clear(): void
    {
        $prefix = $this->namespace . '/';

        foreach (array_keys($this->session->all()) as $key) {
            if (str_starts_with((string) $key, $prefix)) {
                $this->session->remove((string) $key);
            }
        }
    }

    private function key(string $tokenId): string
    {
        return $this->namespace . '/' . $tokenId;
    }

    private function start(): void
    {
        if (!$this->session->isStarted()) {
            $this->session->start();
        }
    }
}
