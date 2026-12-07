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
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Auth\DeclarationScope;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Security\AccessOutcome;
use Middag\Framework\Http\Security\AccessRequirements;
use Middag\Framework\Http\Security\AccessSource;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * The part of the kit about what is refused when a capability cannot be
 * evaluated: a capability the host does not know, a checker that throws, a
 * requirement whose scope is refused. Every one of them denies (403), never
 * grants, never answers 500.
 *
 * @api
 */
abstract class UnknownCapabilityDeniesConformanceTestCase extends AccessConformanceFixture
{
    #[Test]
    final public function aCapabilityTheHostDoesNotKnowIsDenied(): void
    {
        $this->actAsUser(1, ['known.capability']);

        $outcome = $this->createGate($this->authenticator(), $this->capabilityChecker())->decide(
            $this->declared($this->requirement('unknown.capability')),
            $this->request('GET'),
        );

        $this->assertSame(AccessOutcome::CapabilityDenied, $outcome);
    }

    #[Test]
    final public function aCheckerThatThrowsDenies(): void
    {
        $this->actAsUser(1, ['known.capability']);
        $throwing = new class implements CapabilityCheckerInterface {
            public function isGranted(CapabilityRequirement $requirement): bool
            {
                throw new RuntimeException('The capability backend is down.');
            }
        };

        $outcome = $this->createGate($this->authenticator(), $throwing)->decide(
            $this->declared($this->requirement('known.capability')),
            $this->request('GET'),
        );

        $this->assertSame(AccessOutcome::CapabilityDenied, $outcome);
    }

    #[Test]
    final public function aRequirementWithMixedScopeSourcesIsDenied(): void
    {
        $this->actAsUser(1, ['known.capability']);

        // The requirement states an instance id with no level, while the
        // declaration states the level: the pair would come from two sources,
        // so the scope is refused (null) and a checker must deny it.
        $mixed = CapabilityRequirement::from($this->requirement('known.capability'), ['instanceid' => 5])
            ->withDeclarationScope(new DeclarationScope('system', 0));
        $this->assertNull($mixed->scope());

        $outcome = $this->createGate($this->authenticator(), $this->capabilityChecker())->decide(
            $this->declared($mixed),
            $this->request('GET'),
        );

        $this->assertSame(AccessOutcome::CapabilityDenied, $outcome);
    }

    final protected function declared(CapabilityRequirement ...$requirements): AccessRequirements
    {
        return new AccessRequirements(true, array_values($requirements), AccessSource::Declared, false, Csrf::DEFAULT_ID);
    }
}
