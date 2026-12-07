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
use Middag\Framework\Tests\Conformance\Fixture\PerEntryHostSessionStorage;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\HttpFoundation\Request;

/**
 * The CSRF verifier conformance kit run against a host that keeps the session
 * per entry (FW-021): on its stateless entry the session cookie is never read,
 * and the kit proves it with the host's storage.
 *
 * @internal
 */
#[CoversNothing]
final class CsrfTokenVerifierPerEntryHookTest extends CsrfTokenVerifierConformanceTestCase
{
    private ?BearerHookCsrfVerifier $verifier = null;

    protected function tearDown(): void
    {
        unset($_COOKIE[BearerHookCsrfVerifier::SESSION_COOKIE]);
        parent::tearDown();
    }

    protected function verifier(): CsrfTokenVerifierInterface
    {
        return $this->hookVerifier();
    }

    protected function sign(Request $request, string $tokenId): void
    {
        $request->headers->set('X-CSRF-Token', $this->hookVerifier()->getToken($request, $tokenId));
    }

    protected function anotherSessionVerifier(): CsrfTokenVerifierInterface
    {
        return new BearerHookCsrfVerifier(new PerEntryHostSessionStorage(true, BearerHookCsrfVerifier::SESSION_COOKIE));
    }

    protected function hostSessionIsPerEntry(): bool
    {
        return true;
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
        // The real cookie, as the browser sends it; the stateless entry ignores it.
        BearerHookCsrfVerifier::sendSessionCookie($request, 'alice');
    }

    private function hookVerifier(): BearerHookCsrfVerifier
    {
        return $this->verifier ??= new BearerHookCsrfVerifier(new PerEntryHostSessionStorage(true, BearerHookCsrfVerifier::SESSION_COOKIE));
    }
}
