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
use Symfony\Component\Security\Csrf\CsrfToken;

/**
 * The standalone verifier: the Symfony token manager over the session storage
 * (FW-021). The value it hands out is the masked token, a different string on
 * every call; the stored token does not change until the storage is cleared.
 *
 * @api
 */
final class SymfonyCsrfTokenVerifier extends AbstractCsrfTokenVerifier
{
    public function __construct(
        private readonly CsrfTokenVerifierFactory $factory,
    ) {}

    public function getToken(Request $request, string $tokenId): string
    {
        return $this->factory->manager($request)->getToken($tokenId)->getValue();
    }

    protected function isTokenValid(Request $request, string $tokenId, string $value): bool
    {
        return $this->factory->manager($request)->isTokenValid(new CsrfToken($tokenId, $value));
    }
}
