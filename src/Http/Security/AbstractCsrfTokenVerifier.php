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

use LogicException;
use Middag\Framework\Http\Session\HostSessionStorage;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * The part of the CSRF verification that is the same on every target
 * (FW-021): {@see self::isRequestValid()} is written once, here.
 *
 * 1. A safe request ({@see SafeRequest}) is valid.
 * 2. Without a cookie session of the host and without an ambient credential
 *    (HTTP Basic or another server-side scheme), the stateless hook (below):
 *    `true` accepts, `false` refuses, `null` goes on. With one, the hook runs
 *    after the origin check instead.
 * 3. The same-origin check ({@see RequestOriginChecker}): `false` is a refusal.
 * 4. {@see self::candidates()} lists the values the client sent. The request is
 *    valid when any candidate validates, so the `X-XSRF-TOKEN` that an axios
 *    client sends on its own (the token of another id) does not hide a correct
 *    `_token`. No candidate, or none that validates, is a refusal.
 *
 * A host extends it: it adds its own sources to {@see self::candidates()} (the
 * Moodle `sesskey`; the WordPress `_wpnonce` and `X-WP-Nonce`) and implements
 * {@see self::isTokenValid()} over its own check. A host verifier that holds
 * one value per session ignores the token id.
 *
 * A host request that carries no cookie session (a web service token) is
 * checked by {@see self::statelessRequestIsValid()}. The hook is consulted
 * after the safe-method check and before the origin check, and only when the
 * container gave the verifier a {@see HostSessionStorage} through
 * {@see self::useHostSession()} and that storage says the host has no session
 * open. Without the storage, or with the host session open, the hook is never
 * consulted, and the origin check and the token decide, even when the request
 * also carries an explicit token. The decision of when to consult it is
 * private, so a host cannot widen it. As with a stateless firewall in Symfony,
 * a request the hook accepts skips the origin check: its credential is not
 * ambient, so a cross-origin page cannot make the browser send it. A request
 * with an ambient credential (an `Authorization` scheme other than `Bearer`,
 * or `PHP_AUTH_USER`, `PHP_AUTH_DIGEST`, `AUTH_TYPE`, `REMOTE_USER` from the
 * server) always passes the origin check first, whatever the hook answers,
 * because the browser keeps and sends those credentials by itself.
 *
 * @api
 */
abstract class AbstractCsrfTokenVerifier implements CsrfTokenVerifierInterface
{
    public const string HEADER = 'X-CSRF-Token';

    public const string XSRF_HEADER = 'X-XSRF-TOKEN';

    public const string FIELD = '_token';

    private ?HostSessionStorage $hostSession = null;

    private bool $hostSessionSet = false;

    /**
     * The host's session storage, set once by the container wiring. Without it
     * the stateless hook is never consulted.
     *
     * @throws LogicException on a second call, so nothing but the wiring sets the gate
     */
    final public function useHostSession(?HostSessionStorage $storage): void
    {
        if ($this->hostSessionSet) {
            throw new LogicException(sprintf('The host session storage of "%s" is already set; only the container wiring sets it, once.', static::class));
        }

        $this->hostSession = $storage;
        $this->hostSessionSet = true;
    }

    final public function isRequestValid(Request $request, string $tokenId): bool
    {
        if (SafeRequest::check($request)) {
            return true;
        }

        $stateless = !$this->cookieSessionAuthenticated();
        // HTTP Basic and the other server-side schemes are credentials the browser
        // keeps and sends by itself: with one, the origin check runs before the hook.
        $ambient = $this->carriesAmbientCredentials($request);

        if ($stateless && !$ambient && null !== ($answer = $this->statelessRequestIsValid($request, $tokenId))) {
            return $answer;
        }

        if (false === RequestOriginChecker::check($request)) {
            return false;
        }

        if ($stateless && $ambient && null !== ($answer = $this->statelessRequestIsValid($request, $tokenId))) {
            return $answer;
        }

        foreach ($this->candidates($request) as $candidate) {
            if ($this->isTokenValid($request, $tokenId, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The host's own check of a request that carries no cookie session: `true`
     * accepts it without the origin check, `false` refuses it, `null` says it
     * is not a stateless request of this host and the origin check and the
     * token decide. Consulted only when the host session storage says no
     * session is open.
     *
     * Return `true` only for a credential the browser never attaches on its
     * own: an `Authorization: Bearer` header, or a token parameter such as the
     * Moodle `wstoken`. Never for a cookie, and never for HTTP Basic or another server-side scheme, which the
     * browser keeps and sends again by itself.
     */
    protected function statelessRequestIsValid(Request $request, string $tokenId): ?bool
    {
        return null;
    }

    /**
     * The values the client sent, in order and without empty ones: the header
     * `X-CSRF-Token`, the header `X-XSRF-TOKEN`, then `_token` from the form or
     * JSON body. A host overrides it to add its own sources.
     *
     * @return list<string>
     */
    protected function candidates(Request $request): array
    {
        $values = [
            $request->headers->get(self::HEADER),
            $request->headers->get(self::XSRF_HEADER),
            $this->field($request),
        ];

        return array_values(array_unique(array_filter(
            $values,
            static fn (mixed $value): bool => is_string($value) && '' !== $value,
        )));
    }

    /**
     * Whether `$value`, one of the candidates, is a valid token for `$tokenId`.
     */
    abstract protected function isTokenValid(Request $request, string $tokenId, string $value): bool;

    /**
     * Whether the request rides a cookie session, so the stateless hook stays
     * closed: always, unless a host storage is set and says no session is open.
     */
    private function cookieSessionAuthenticated(): bool
    {
        if (!$this->hostSession instanceof HostSessionStorage) {
            return true;
        }

        return $this->hostSession->hostSessionActive();
    }

    /**
     * Whether the request carries a credential the browser can attach on its
     * own: an `Authorization` header with any scheme but `Bearer` (Basic,
     * Digest, Negotiate, NTLM; any case, surrounding spaces ignored), or the
     * `PHP_AUTH_USER`, `PHP_AUTH_DIGEST`, `AUTH_TYPE` or `REMOTE_USER` a server
     * fills in, sometimes after taking the header away.
     */
    private function carriesAmbientCredentials(Request $request): bool
    {
        $authorization = $request->headers->get('Authorization');

        if (\is_string($authorization) && '' !== trim($authorization) && 1 !== preg_match('/^\s*bearer(?:\s|$)/i', $authorization)) {
            return true;
        }

        foreach (['PHP_AUTH_USER', 'PHP_AUTH_DIGEST', 'AUTH_TYPE', 'REMOTE_USER'] as $name) {
            if (null !== $request->server->get($name) && '' !== $request->server->get($name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * `_token` from the form or JSON body. A body that cannot be read has no field.
     */
    private function field(Request $request): ?string
    {
        try {
            $value = $request->getPayload()->all()[self::FIELD] ?? null;
        } catch (Throwable) {
            return null;
        }

        return is_string($value) ? $value : null;
    }
}
