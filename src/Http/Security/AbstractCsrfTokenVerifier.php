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
 * @api
 */
abstract class AbstractCsrfTokenVerifier implements CsrfTokenVerifierInterface
{
    public const string HEADER = 'X-CSRF-Token';

    public const string XSRF_HEADER = 'X-XSRF-TOKEN';

    public const string FIELD = '_token';

    final public function isRequestValid(Request $request, string $tokenId): bool
    {
        if (SafeRequest::check($request)) {
            return true;
        }

        if (false === RequestOriginChecker::check($request)) {
            return false;
        }

        foreach ($this->candidates($request) as $candidate) {
            if ($this->isTokenValid($request, $tokenId, $candidate)) {
                return true;
            }
        }

        return false;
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
