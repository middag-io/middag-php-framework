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

use Middag\Framework\Http\Security\Conformance\CsrfTokenVerifierConformanceTestCase;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Http\Session\HostSessionStorage;
use Middag\Framework\Tests\Conformance\Fixture\BearerHookCsrfVerifier;
use Middag\Framework\Tests\Conformance\Fixture\CookieHostSessionStorage;
use Middag\Framework\Tests\Http\Support\CsrfHarness;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\HttpFoundation\Request;

/**
 * A host verifier that accepts every request, a token or not, and claims to
 * keep the session per entry while its stateless entry opens the session from
 * the cookie.
 *
 * @internal
 */
#[CoversNothing]
final class CsrfTokenVerifierViolation extends CsrfTokenVerifierConformanceTestCase implements ViolatesTheKit
{
    private ?CsrfHarness $harness = null;

    private ?CookieHostSessionStorage $storage = null;

    protected function tearDown(): void
    {
        unset($_COOKIE[BearerHookCsrfVerifier::SESSION_COOKIE]);
        parent::tearDown();
    }

    public static function brokenClauses(): array
    {
        return ['aMissingTokenIsRefused', 'anEmptyTokenIsRefused', 'aCookieSessionKeepsTheStatelessHookClosed', 'anAmbientCredentialKeepsAStatelessRequestOnTheOriginCheck', 'aValidCredentialOfAnotherUserWithTheVictimsCookieIsRefused'];
    }

    protected function verifier(): CsrfTokenVerifierInterface
    {
        return new AlwaysValidCsrfVerifier($this->harness()->verifier);
    }

    protected function sign(Request $request, string $tokenId): void
    {
        $request->headers->set('X-CSRF-Token', $this->harness()->verifier->getToken($request, $tokenId));
    }

    protected function anotherSessionVerifier(): CsrfTokenVerifierInterface
    {
        return new AlwaysValidCsrfVerifier((new CsrfHarness())->verifier);
    }

    protected function hostSessionIsPerEntry(): bool
    {
        return true;
    }

    protected function hostSessionStorage(): HostSessionStorage
    {
        return $this->storage ??= new CookieHostSessionStorage(BearerHookCsrfVerifier::SESSION_COOKIE);
    }

    protected function statelessRequest(): Request
    {
        $request = $this->request('POST');
        $request->headers->set('Authorization', 'Bearer good-bearer');

        return $request;
    }

    protected function statelessRequestOfAnotherUser(): Request
    {
        $request = $this->request('POST');
        $request->headers->set('Authorization', 'Bearer mallory-bearer');

        return $request;
    }

    protected function withCookieSession(Request $request): void
    {
        BearerHookCsrfVerifier::sendSessionCookie($request, 'alice');
    }

    private function harness(): CsrfHarness
    {
        return $this->harness ??= new CsrfHarness();
    }
}
