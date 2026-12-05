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

use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\Conformance\AccessInvariantConformanceTestCase;
use Middag\Framework\Tests\Conformance\StandaloneAccessPorts;
use Middag\Framework\Tests\Http\Support\CsrfHarness;
use Middag\Framework\Tests\Http\Support\StatelessProbeVerifier;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * A host gate wired with a CSRF verifier that accepts every request, and a
 * stateless hook that accepts every request without a credential.
 *
 * @internal
 */
#[CoversNothing]
final class AccessInvariantViolation extends AccessInvariantConformanceTestCase implements ViolatesTheKit
{
    use StandaloneAccessPorts;

    public static function brokenClauses(): array
    {
        return [
            'aPostWithoutATokenIsRefusedByTheSameFunctionBeforeAnythingRuns',
            'aPostWithoutATokenIsRefusedWhenTheHostSessionIsClosedAndTheHookDoesNotAccept',
        ];
    }

    protected function hostCsrfVerifier(): StatelessProbeVerifier
    {
        return new StatelessProbeVerifier(true);
    }

    protected function createGate(
        ?AuthenticatorInterface $authenticator = null,
        ?CapabilityCheckerInterface $capabilities = null,
    ): AccessGate {
        $reference = new CsrfHarness();

        return new AccessGate(
            $authenticator,
            $capabilities,
            AccessDefault::forAuthenticator($authenticator instanceof AuthenticatorInterface),
            null,
            new AlwaysValidCsrfVerifier($reference->verifier),
        );
    }
}
