<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Auth;

use InvalidArgumentException;
use LogicException;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\SessionGenerationStoreInterface;
use Middag\Framework\Http\Session\DatabaseSessionGenerationStore;
use Middag\Framework\Http\Session\SessionRegenerationFailedException;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;
use WeakMap;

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
 * With a {@see SessionGenerationStoreInterface}, the login copies the number of
 * the person into the session, and a session whose number is not the one of
 * the person now is refused and invalidated whole. A session with no number
 * counts as 0. The number is read once in each main request; with no request,
 * or no request stack, at each call. When it cannot be read, the error
 * propagates and nobody is let in. Without a store, {@see self::endAllSessions()}
 * throws and nothing else changes.
 *
 * The session ends `$lifetime` seconds after the login, even in use, and is
 * then refused and invalidated whole in the same way. The time is kept in the
 * session and checked here, so a cookie kept for longer opens nothing. A
 * session with no login time, from a version that did not write one, is refused.
 *
 * This is the standalone path only. A host rotates its own session and token
 * and does not use this class.
 *
 * @api
 */
final readonly class SessionAuthenticator implements AuthenticatorInterface
{
    /** How long a session lasts after the login, in seconds: 12 hours. */
    public const int DEFAULT_LIFETIME = 43_200;

    /**
     * Reserved session key holding the `['id' => int|string, 'attributes' => array]` record,
     * the time of the login, and the generation of the session when a store is bound.
     */
    private const string SESSION_KEY = '_middag_auth';

    /** The key of the generation inside the record; {@see self::user()} does not show it. */
    private const string GENERATION = 'generation';

    /** The key of the time of the login inside the record, a Unix timestamp; {@see self::user()} does not show it. */
    private const string LOGGED_IN_AT = 'logged_in_at';

    private ClockInterface $clock;

    /** @var WeakMap<Request, array<int|string, int>> the generation of each person, as this request read it */
    private WeakMap $generationsRead;

    /**
     * @param null|ClockInterface $clock    the time of the server when null
     * @param int                 $lifetime seconds between the login and the end of the session
     *
     * @throws InvalidArgumentException when the lifetime is not positive
     */
    public function __construct(
        private SessionInterface $session,
        private ClearableTokenStorageInterface $csrfStorage,
        private string $loginPath = '/login',
        private ?RequestStack $requestStack = null,
        private ?SessionGenerationStoreInterface $generations = null,
        ?ClockInterface $clock = null,
        private int $lifetime = self::DEFAULT_LIFETIME,
    ) {
        if ($lifetime < 1) {
            throw new InvalidArgumentException('The lifetime of a session must be at least one second.');
        }

        $this->clock = $clock ?? new NativeClock();
        $this->generationsRead = new WeakMap();
    }

    /**
     * @throws InvalidArgumentException           when the id is an empty string
     * @throws SessionRegenerationFailedException when the session id cannot be regenerated; nothing is written
     */
    public function login(int|string $userId, array $attributes = []): void
    {
        if ('' === $userId) {
            throw new InvalidArgumentException('The user id of a login cannot be an empty string.');
        }

        // Read first: a store that fails leaves the session as it was.
        $generation = $this->generations instanceof SessionGenerationStoreInterface ? $this->generationOf($this->generations, $userId) : null;

        // Migrate the session (new id, old one destroyed) before persisting
        // the identity to defeat session fixation, and drop the CSRF tokens so
        // a token read before the login does not validate after it.
        // The native storage cannot regenerate an id it has not opened yet.
        $this->session->start();

        // A failed migration (headers already sent) keeps the old id: abort
        // before the identity is written, or the login would sit on a fixable id.
        // What another login left is not handed to this one, nor what a login
        // that ended had. What a visitor did before signing in stays.
        $renewed = $this->leftByAnotherLogin($userId, $generation) ? $this->session->invalidate() : $this->session->migrate(true);

        if (!$renewed) {
            throw new SessionRegenerationFailedException('The session id could not be regenerated for the login; the identity was not written.');
        }

        $this->csrfStorage->clear();

        $record = ['id' => $userId, 'attributes' => $attributes, self::LOGGED_IN_AT => $this->now()];

        if (null !== $generation) {
            $record[self::GENERATION] = $generation;
        }

        $this->session->set(self::SESSION_KEY, $record);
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

    /**
     * Advance the generation of the person, so every session of an earlier
     * one is refused from its next request on.
     *
     * When the person is the one of this session, the session ends in the same
     * call, as in {@see self::logout()}. With `$keepCurrent` it receives the
     * number of this call and stays, unless another call had already ended it.
     *
     * @throws InvalidArgumentException when the id is an empty string
     * @throws LogicException           when no store is bound; nothing is ended
     */
    public function endAllSessions(int|string $userId, bool $keepCurrent = false): void
    {
        if (!$this->generations instanceof SessionGenerationStoreInterface) {
            throw new LogicException(sprintf(
                'The sessions of a person cannot be ended: no %1$s is bound. Bind %1$s in config/services.php, for example to %2$s, which needs its table.',
                SessionGenerationStoreInterface::class,
                DatabaseSessionGenerationStore::class,
            ));
        }

        if ('' === $userId) {
            throw new InvalidArgumentException('The user id whose sessions end cannot be an empty string.');
        }

        // The session keeps this number and never reads it again: between the
        // two, another call may have ended everything.
        $generation = $this->generations->advance($userId);
        $this->remember($userId, $generation);

        $record = $this->hasSession() ? $this->session->get(self::SESSION_KEY) : null;

        // 42 and '42' are the same person here: a session is never left open
        // because of the type the caller holds.
        if (!is_array($record) || (string) $this->idIn($record) !== (string) $userId) {
            return;
        }

        // A jump of more than one says that another call had ended this session.
        if ($keepCurrent && $generation === $this->generationIn($record) + 1) {
            $record[self::GENERATION] = $generation;
            $this->session->set(self::SESSION_KEY, $record);

            return;
        }

        $this->refuse();
    }

    public function check(): bool
    {
        return $this->id() !== null;
    }

    public function id(): int|string|null
    {
        $record = $this->record();

        return null === $record ? null : $this->idIn($record);
    }

    public function user(): ?array
    {
        $record = $this->record();
        unset($record[self::GENERATION], $record[self::LOGGED_IN_AT]);

        return $record;
    }

    public function loginPath(): string
    {
        return $this->loginPath;
    }

    /**
     * Whether the open session holds a login that a reading would accept. It
     * opens no session, ends none and reads no store: a number that this request
     * has not read yet counts as not known, and the answer is no.
     *
     * @internal for the log, which must change nothing
     */
    public function holdsAValidLogin(): bool
    {
        $record = $this->session->isStarted() ? $this->session->get(self::SESSION_KEY) : null;

        if (!is_array($record) || $this->isOver($record)) {
            return false;
        }

        $id = $this->idIn($record);

        if (null === $id || !$this->generations instanceof SessionGenerationStoreInterface) {
            return null !== $id;
        }

        $request = $this->requestStack?->getMainRequest();
        $read = $request instanceof Request ? ($this->generationsRead[$request] ?? []) : [];

        return isset($read[$id]) && $read[$id] === $this->generationIn($record);
    }

    /**
     * Whether the open session holds the login of another person, or one that
     * is over or was ended. 42 and '42' are the same person.
     */
    private function leftByAnotherLogin(int|string $userId, ?int $generation): bool
    {
        $record = $this->session->get(self::SESSION_KEY);

        if (!is_array($record)) {
            return false;
        }

        return (string) $this->idIn($record) !== (string) $userId
            || $this->isOver($record)
            || (null !== $generation && $this->generationIn($record) !== $generation);
    }

    /**
     * The record of the session, or null when there is none or when the
     * session was ended. The one place that reads an identity.
     *
     * @return null|array<string, mixed>
     */
    private function record(): ?array
    {
        $record = $this->hasSession() ? $this->session->get(self::SESSION_KEY) : null;

        if (!is_array($record)) {
            return null;
        }

        if ($this->isOver($record)) {
            $this->refuse();

            return null;
        }

        if (!$this->generations instanceof SessionGenerationStoreInterface) {
            return $record;
        }

        $id = $this->idIn($record);

        if (null === $id) {
            return null;
        }

        if ($this->generationOf($this->generations, $id) === $this->generationIn($record)) {
            return $record;
        }

        $this->refuse();

        return null;
    }

    /**
     * Invalidate the session whole. The result of the migration is not
     * needed: the data is gone, and what refused the old id refuses it again.
     */
    private function refuse(): void
    {
        $this->session->start();
        $this->session->invalidate();
        $this->csrfStorage->clear();
    }

    /**
     * Whether the time of the session is over. One with no login time is.
     *
     * @param array<array-key, mixed> $record
     */
    private function isOver(array $record): bool
    {
        $loggedInAt = $record[self::LOGGED_IN_AT] ?? null;

        return !is_int($loggedInAt) || $this->now() - $loggedInAt >= $this->lifetime;
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    /**
     * @param array<array-key, mixed> $record
     */
    private function idIn(array $record): int|string|null
    {
        $id = $record['id'] ?? null;

        return is_int($id) || (is_string($id) && '' !== $id) ? $id : null;
    }

    /**
     * The number the session holds: 0 for one opened with no store bound.
     *
     * @param array<array-key, mixed> $record
     */
    private function generationIn(array $record): int
    {
        $generation = $record[self::GENERATION] ?? null;

        return is_int($generation) ? $generation : 0;
    }

    /**
     * The number of the person now, read once in each main request.
     */
    private function generationOf(SessionGenerationStoreInterface $store, int|string $userId): int
    {
        $request = $this->requestStack?->getMainRequest();
        $read = $request instanceof Request ? ($this->generationsRead[$request] ?? []) : [];

        if (isset($read[$userId])) {
            return $read[$userId];
        }

        $generation = $store->current($userId);
        $this->remember($userId, $generation);

        return $generation;
    }

    private function remember(int|string $userId, int $generation): void
    {
        $request = $this->requestStack?->getMainRequest();

        if ($request instanceof Request) {
            $this->generationsRead[$request] = [$userId => $generation] + ($this->generationsRead[$request] ?? []);
        }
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
