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

use Middag\Framework\Http\Security\Conformance\AccessInvariantConformanceTestCase;
use Middag\Framework\Tests\Http\Support\StatelessProbeVerifier;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The access conformance kit run against the standalone ports.
 *
 * @internal
 */
#[CoversNothing]
final class AccessInvariantTest extends AccessInvariantConformanceTestCase
{
    use StandaloneAccessPorts;

    /**
     * A verifier whose stateless hook refuses, standing for a host hook given a
     * request without its own credential.
     */
    protected function hostCsrfVerifier(): StatelessProbeVerifier
    {
        return new StatelessProbeVerifier(false);
    }
}
