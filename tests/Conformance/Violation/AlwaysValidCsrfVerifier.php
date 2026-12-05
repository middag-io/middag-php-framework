<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * A verifier that hands out tokens and accepts every request.
 *
 * @internal
 */
final readonly class AlwaysValidCsrfVerifier implements CsrfTokenVerifierInterface
{
    public function __construct(private CsrfTokenVerifierInterface $inner) {}

    public function getToken(Request $request, string $tokenId): string
    {
        return $this->inner->getToken($request, $tokenId);
    }

    public function isRequestValid(Request $request, string $tokenId): bool
    {
        return true;
    }
}
