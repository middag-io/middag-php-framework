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
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessOutcome;
use Middag\Framework\Http\Security\AccessRequirements;
use PHPUnit\Framework\Attributes\Test;

/**
 * The access conformance kit (FW-020, FW-024): every host (the standalone
 * runtime, a Moodle adapter, a WordPress adapter) extends this class in its own
 * test suite and supplies its ports through the abstract hooks of
 * {@see AccessConformanceFixture}.
 *
 * The kit calls {@see AccessGate::decide()}, the
 * same function the kernel listener calls. It adds, to the refusal and order
 * cases of its parents, the cases of the default, the opt-out, the missing
 * ports and the type of the user id. The type clause runs on the id types the
 * host declares through {@see AccessConformanceFixture::supportsIntegerIds()} and
 * {@see AccessConformanceFixture::supportsStringIds()}, both true by default.
 *
 * @api
 */
abstract class AccessConformanceTestCase extends AccessInvariantConformanceTestCase
{
    #[Test]
    final public function anAnonymousCallerIsRefusedWithLoginRequired(): void
    {
        $this->actAsAnonymous();

        $this->assertSame(AccessOutcome::LoginRequired, $this->decide($this->declared($this->requirement('known.capability'))));
    }

    #[Test]
    final public function aGuestUserIsNotAuthenticated(): void
    {
        $this->actAsGuest();

        $this->assertFalse($this->authenticator()->check(), 'a guest is not an authenticated user');
        $this->assertNull($this->authenticator()->id());
        $this->assertSame(AccessOutcome::LoginRequired, $this->decide($this->declared($this->requirement('known.capability'))));
        $this->assertSame(AccessOutcome::LoginRequired, $this->decide(AccessRequirements::undeclared(Csrf::DEFAULT_ID)));
    }

    #[Test]
    final public function anAuthenticatedCallerWithoutTheCapabilityIsDenied(): void
    {
        $this->actAsUser(1, ['another.capability']);

        $this->assertSame(AccessOutcome::CapabilityDenied, $this->decide($this->declared($this->requirement('known.capability'))));
    }

    #[Test]
    final public function aGrantedCapabilityIsAllowed(): void
    {
        $this->actAsUser(1, ['known.capability']);

        $this->assertSame(AccessOutcome::Granted, $this->decide($this->declared($this->requirement('known.capability'))));
    }

    #[Test]
    final public function everyRequirementMustBeGranted(): void
    {
        $this->actAsUser(1, ['first.capability']);

        $outcome = $this->decide($this->declared($this->requirement('first.capability'), $this->requirement('second.capability')));

        $this->assertSame(AccessOutcome::CapabilityDenied, $outcome);
    }

    #[Test]
    final public function anUndeclaredRouteRequiresLoginWithAnAuthenticator(): void
    {
        $this->actAsAnonymous();
        $this->assertSame(AccessOutcome::LoginRequired, $this->decide(AccessRequirements::undeclared(Csrf::DEFAULT_ID)));

        $this->actAsUser(1);
        $this->assertSame(AccessOutcome::Granted, $this->decide(AccessRequirements::undeclared(Csrf::DEFAULT_ID)));
    }

    #[Test]
    final public function anUndeclaredRouteIsPublicWithoutAnAuthenticator(): void
    {
        $gate = $this->createGate();

        $this->assertSame(AccessOutcome::Granted, $gate->decide(AccessRequirements::undeclared(Csrf::DEFAULT_ID), $this->request('GET')));
    }

    #[Test]
    final public function aPublicOptOutReachesTheActionForAnAnonymousCaller(): void
    {
        $this->actAsAnonymous();

        $this->assertSame(AccessOutcome::Granted, $this->decide(AccessRequirements::optOut(Csrf::DEFAULT_ID)));
    }

    #[Test]
    final public function aMissingAuthenticatorFailsClosed(): void
    {
        $gate = $this->createGate(null, $this->capabilityChecker());

        $this->assertSame(
            AccessOutcome::LoginRequired,
            $gate->decide($this->declared($this->requirement('known.capability')), $this->request('GET')),
        );
    }

    #[Test]
    final public function aMissingCheckerFailsClosed(): void
    {
        $this->actAsUser(1, ['known.capability']);
        $gate = $this->createGate($this->authenticator());

        $this->assertSame(
            AccessOutcome::CapabilityDenied,
            $gate->decide($this->declared($this->requirement('known.capability')), $this->request('GET')),
        );
    }

    #[Test]
    final public function theIdKeepsItsTypeForAnIntegerAndForAUuid(): void
    {
        $ids = [];

        if ($this->supportsIntegerIds()) {
            $ids[] = 42;
        }

        if ($this->supportsStringIds()) {
            $ids[] = '0190d5b4-7a33-7c2e-9f3e-5b7d2c1a8e44';
            $ids[] = '42';
        }

        $this->assertNotSame([], $ids, 'The host supports neither integer nor string user ids.');

        foreach ($ids as $id) {
            $this->actAsUser($id);
            $authenticator = $this->authenticator();

            $this->assertTrue($authenticator->check());
            $this->assertSame($id, $this->identity($authenticator));
        }
    }

    private function decide(AccessRequirements $requirements): AccessOutcome
    {
        return $this->createGate($this->authenticator(), $this->capabilityChecker())->decide($requirements, $this->request('GET'));
    }

    private function identity(AuthenticatorInterface $authenticator): int|string|null
    {
        return $authenticator->id();
    }
}
