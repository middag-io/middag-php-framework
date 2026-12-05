<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Support;

use Middag\Framework\Http\Security\AbstractCsrfTokenVerifier;
use Symfony\Component\HttpFoundation\Request;

/**
 * A verifier built on the abstract one, with a stateless hook whose answer the
 * test sets, and a token check that accepts only `good-token`. It records
 * every call of the hook.
 *
 * @internal
 */
final class StatelessProbeVerifier extends AbstractCsrfTokenVerifier
{
    public int $hookCalls = 0;

    public function __construct(
        private readonly ?bool $hookAnswer = null,
    ) {}

    public function getToken(Request $request, string $tokenId): string
    {
        return 'good-token';
    }

    protected function statelessRequestIsValid(Request $request, string $tokenId): ?bool
    {
        ++$this->hookCalls;

        return $this->hookAnswer;
    }

    protected function isTokenValid(Request $request, string $tokenId, string $value): bool
    {
        return 'good-token' === $value;
    }
}
