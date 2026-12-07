<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Auth;

use InvalidArgumentException;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Session\SessionRegenerationFailedException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * Session-backed authenticator — the batteries-included {@see AuthenticatorInterface}.
 *
 * Persists the authenticated identity under a single reserved session key;
 * login migrates the session and logout invalidates it, and both clear the
 * CSRF token storage, as Symfony's `SessionAuthenticationStrategy` does. Holds
 * no credential logic: the application verifies the password (or token, OIDC,
 * …) against its own user store, then calls {@see self::login()} with the
 * resolved id. The session is the Symfony {@see SessionInterface}; the storage
 * backend (native, mock) is chosen by the composition.
 *
 * With a request stack, reading the identity never starts a session: {@see self::id()}
 * and {@see self::user()} answer null while the session is not started and the
 * main request carries no session cookie, and null when there is no request
 * (a CLI, a worker), so a stateless route or a bus dispatch asking "who is
 * acting?" does not open one (FW-008). An error of the storage of a session
 * that exists still propagates. Without a request stack the session is read as
 * before, which may start it.
 *
 * This is the standalone path only. A host rotates its own session and token
 * and does not use this class.
 *
 * @api
 */
final readonly class SessionAuthenticator implements AuthenticatorInterface
{
    /**
     * Reserved session key holding the `['id' => int|string, 'attributes' => array]` record.
     */
    private const string SESSION_KEY = '_middag_auth';

    public function __construct(
        private SessionInterface $session,
        private ClearableTokenStorageInterface $csrfStorage,
        private string $loginPath = '/login',
        private ?RequestStack $requestStack = null,
    ) {}

    /**
     * @throws InvalidArgumentException           when the id is an empty string
     * @throws SessionRegenerationFailedException when the session id cannot be regenerated; nothing is written
     */
    public function login(int|string $userId, array $attributes = []): void
    {
        if ('' === $userId) {
            throw new InvalidArgumentException('The user id of a login cannot be an empty string.');
        }

        // Migrate the session (new id, old one destroyed) before persisting
        // the identity to defeat session fixation, and drop the CSRF tokens so
        // a token read before the login does not validate after it.
        // The native storage cannot regenerate an id it has not opened yet.
        $this->session->start();

        // A failed migration (headers already sent) keeps the old id: abort
        // before the identity is written, or the login would sit on a fixable id.
        if (!$this->session->migrate(true)) {
            throw new SessionRegenerationFailedException('The session id could not be regenerated for the login; the identity was not written.');
        }

        $this->csrfStorage->clear();

        $this->session->set(self::SESSION_KEY, [
            'id' => $userId,
            'attributes' => $attributes,
        ]);
    }

    /**
     * Invalidate the whole session, as Symfony's logout does by default
     * (Session::invalidate(): clear, then migrate to a new id), then clear the
     * CSRF tokens.
     *
     * Dropping only the identity would leave the previous user's flash
     * messages, CSRF token and any other data readable under the same id.
     * Write data meant for the next request (a "logged out" flash) after
     * calling this.
     *
     * @throws SessionRegenerationFailedException when the session id cannot be regenerated
     */
    public function logout(): void
    {
        $this->session->start();
        $invalidated = $this->session->invalidate();
        $this->csrfStorage->clear();

        if (!$invalidated) {
            throw new SessionRegenerationFailedException('The session id could not be regenerated for the logout; the old id is still live.');
        }
    }

    public function check(): bool
    {
        return $this->id() !== null;
    }

    public function id(): int|string|null
    {
        if (!$this->hasSession()) {
            return null;
        }

        $record = $this->session->get(self::SESSION_KEY);

        if (is_array($record) && (is_int($record['id'] ?? null) || (is_string($record['id'] ?? null) && '' !== $record['id']))) {
            return $record['id'];
        }

        return null;
    }

    public function user(): ?array
    {
        if (!$this->hasSession()) {
            return null;
        }

        $record = $this->session->get(self::SESSION_KEY);

        return is_array($record) ? $record : null;
    }

    public function loginPath(): string
    {
        return $this->loginPath;
    }

    /**
     * Whether reading the session may hold an identity: it is started, or the
     * main request carries its cookie (what `Request::hasPreviousSession()`
     * checks, read against this session's name). With no request stack, true,
     * as before.
     */
    private function hasSession(): bool
    {
        if (!$this->requestStack instanceof RequestStack || $this->session->isStarted()) {
            return true;
        }

        $request = $this->requestStack->getMainRequest();

        return $request instanceof Request && $request->cookies->has($this->session->getName());
    }
}
