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

/**
 * The CSRF verification port of the access gate (FW-021, FW-020 step 3).
 *
 * The standalone runtime binds the Symfony token manager; a host binds its own
 * check (the Moodle sesskey, the WordPress nonce).
 *
 * @api
 */
interface CsrfTokenVerifierInterface
{
    /**
     * The value the client echoes back. For the standalone verifier it is the
     * masked token, different on every call.
     */
    public function getToken(Request $request, string $tokenId): string;

    /**
     * True for a safe request ({@see SafeRequest}); otherwise the origin check,
     * then any candidate token that validates.
     */
    public function isRequestValid(Request $request, string $tokenId): bool;
}
