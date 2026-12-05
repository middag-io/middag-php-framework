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

use Middag\Framework\Http\Session\HostSessionStorage;
use LogicException;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * The part of the CSRF verification that is the same on every target
 * (FW-021): {@see self::isRequestValid()} is written once, here.
 *
 * 1. A safe request ({@see SafeRequest}) is valid.
 * 2. The same-origin check ({@see RequestOriginChecker}): `false` is a refusal.
 * 3. {@see self::candidates()} lists the values the client sent. The request is
 *    valid when any candidate validates, so the `X-XSRF-TOKEN` that an axios
 *    client sends on its own (the token of another id) does not hide a correct
 *    `_token`. No candidate, or none that validates, is a refusal.
 *
 * A host extends it: it adds its own sources to {@see self::candidates()} (the
 * Moodle `sesskey`; the WordPress `_wpnonce` and `X-WP-Nonce`) and implements
 * {@see self::isTokenValid()} over its own check. A host verifier that holds
 * one value per session ignores the token id.
 *
 * A host request that carries no cookie session (a web service token, an
 * application password) is checked by {@see self::statelessRequestIsValid()}.
 * The hook is consulted only after the safe-method and origin checks, and only
 * when the container gave the verifier a {@see HostSessionStorage} through
 * {@see self::useHostSession()} and that storage says the host has no session
 * open. Without the storage, or with the host session open, the hook is never
 * consulted and the token decides. The decision of when to consult it is
 * private, so a host cannot widen it.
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

        if (false === RequestOriginChecker::check($request)) {
            return false;
        }

        if (!$this->cookieSessionAuthenticated()) {
            $stateless = $this->statelessRequestIsValid($request, $tokenId);

            if (null !== $stateless) {
                return $stateless;
            }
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
     * accepts it, `false` refuses it, `null` says it is not a stateless request
     * of this host and the token path decides. Consulted only when the host
     * session storage says no session is open.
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
