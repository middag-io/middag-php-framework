<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Http\Security\Conformance\CsrfTokenVerifierConformanceTestCase;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Tests\Conformance\Fixture\BearerHookCsrfVerifier;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\HttpFoundation\Request;

/**
 * The CSRF verifier conformance kit run against a host verifier with a
 * stateless hook (FW-021): the cases of the hook's contract run on a real hook.
 *
 * @internal
 */
#[CoversNothing]
final class CsrfTokenVerifierStatelessHookTest extends CsrfTokenVerifierConformanceTestCase
{
    private ?BearerHookCsrfVerifier $verifier = null;

    protected function tearDown(): void
    {
        unset($_COOKIE[BearerHookCsrfVerifier::SESSION_COOKIE]);
        parent::tearDown();
    }

    protected function verifier(): CsrfTokenVerifierInterface
    {
        return $this->verifier ??= new BearerHookCsrfVerifier();
    }

    protected function sign(Request $request, string $tokenId): void
    {
        $request->headers->set('X-CSRF-Token', $this->verifier()->getToken($request, $tokenId));
    }

    protected function anotherSessionVerifier(): CsrfTokenVerifierInterface
    {
        return new BearerHookCsrfVerifier();
    }

    protected function statelessRequest(): Request
    {
        $request = $this->request('POST');
        $request->headers->set('Authorization', 'Bearer good-bearer');

        return $this->hookVerifier()->adopt($request);
    }

    protected function statelessRequestOfAnotherUser(): Request
    {
        $request = $this->request('POST');
        $request->headers->set('Authorization', 'Bearer mallory-bearer');

        return $this->hookVerifier()->adopt($request);
    }

    protected function withCookieSession(Request $request): void
    {
        BearerHookCsrfVerifier::sendSessionCookie($request, 'alice');
    }

    private function hookVerifier(): BearerHookCsrfVerifier
    {
        $verifier = $this->verifier();
        \assert($verifier instanceof BearerHookCsrfVerifier);

        return $verifier;
    }
}
