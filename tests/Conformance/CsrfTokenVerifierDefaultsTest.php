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
use Middag\Framework\Tests\Http\Support\CsrfHarness;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\HttpFoundation\Request;

/**
 * The CSRF verifier conformance kit run against the standalone Symfony verifier.
 *
 * @internal
 */
#[CoversNothing]
final class CsrfTokenVerifierDefaultsTest extends CsrfTokenVerifierConformanceTestCase
{
    private ?CsrfHarness $harness = null;

    protected function verifier(): CsrfTokenVerifierInterface
    {
        return $this->harness()->verifier;
    }

    protected function sign(Request $request, string $tokenId): void
    {
        $request->headers->set('X-CSRF-Token', $this->harness()->verifier->getToken($request, $tokenId));
    }

    protected function anotherSessionVerifier(): CsrfTokenVerifierInterface
    {
        return (new CsrfHarness())->verifier;
    }

    private function harness(): CsrfHarness
    {
        return $this->harness ??= new CsrfHarness();
    }
}
