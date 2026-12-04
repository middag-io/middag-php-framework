<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Security\Conformance;

use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The CSRF verifier conformance kit (FW-021, FW-024): every host that binds its
 * own {@see CsrfTokenVerifierInterface} (the Moodle sesskey, the WordPress
 * nonce) extends this class in its own test suite and supplies the verifier and
 * the way a client sends a valid token.
 *
 * It asserts what the gate relies on: a safe method is valid without a token, a
 * missing token is refused, a divergent origin is refused even with a valid
 * token, and a valid token is accepted. A verifier that holds one value per
 * session (the sesskey) declares it with {@see self::honoursTokenId()} returning
 * `false`.
 *
 * @api
 */
abstract class CsrfTokenVerifierConformanceTestCase extends TestCase
{
    #[Test]
    final public function aSafeMethodIsValidWithoutAToken(): void
    {
        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            $this->assertTrue($this->verifier()->isRequestValid($this->request($method), Csrf::DEFAULT_ID), $method);
        }
    }

    #[Test]
    final public function theTokenTheVerifierHandsOutIsAString(): void
    {
        $this->assertNotSame('', $this->verifier()->getToken($this->request('GET'), Csrf::DEFAULT_ID));
    }

    #[Test]
    final public function aMissingTokenIsRefused(): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $this->assertFalse($this->verifier()->isRequestValid($this->request($method), Csrf::DEFAULT_ID), $method);
        }
    }

    #[Test]
    final public function aValidTokenIsAccepted(): void
    {
        $request = $this->request('POST');
        $this->sign($request, Csrf::DEFAULT_ID);

        $this->assertTrue($this->verifier()->isRequestValid($request, Csrf::DEFAULT_ID));
    }

    #[Test]
    final public function aDivergentOriginIsRefusedEvenWithAValidToken(): void
    {
        $request = $this->request('POST');
        $this->sign($request, Csrf::DEFAULT_ID);
        $request->headers->set('Origin', 'https://evil.example.test');

        $this->assertFalse($this->verifier()->isRequestValid($request, Csrf::DEFAULT_ID));

        $request = $this->request('POST');
        $this->sign($request, Csrf::DEFAULT_ID);
        $request->headers->set('Sec-Fetch-Site', 'cross-site');

        $this->assertFalse($this->verifier()->isRequestValid($request, Csrf::DEFAULT_ID));
    }

    #[Test]
    final public function theTokenIdIsHonouredOrDeclaredIgnored(): void
    {
        $request = $this->request('POST');
        $this->sign($request, 'another_id');

        $this->assertSame(
            !$this->honoursTokenId(),
            $this->verifier()->isRequestValid($request, Csrf::DEFAULT_ID),
            'a token of another id is refused when the verifier honours the id, and accepted when it declares it does not',
        );
    }

    /**
     * The verifier under test. It must return the same instance, with the same
     * session, on every call, so a token made by one call validates in the next.
     */
    abstract protected function verifier(): CsrfTokenVerifierInterface;

    /**
     * Puts a valid token for `$tokenId` on the request the way the host's
     * client sends it (a header, a body field, the sesskey parameter).
     */
    abstract protected function sign(Request $request, string $tokenId): void;

    /**
     * Whether the verifier checks the token id. A verifier with one value per
     * session returns `false`: a token made for another id is then accepted.
     */
    protected function honoursTokenId(): bool
    {
        return true;
    }

    /**
     * A same-origin request with the given method and no token.
     */
    protected function request(string $method): Request
    {
        return Request::create('https://app.example.test/resource', $method);
    }
}
