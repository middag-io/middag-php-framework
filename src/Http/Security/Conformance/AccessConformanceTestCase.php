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
use Throwable;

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
 * The clauses on ending the sessions of a person open several sessions through
 * {@see self::openSession()} and read them, one request each, through
 * {@see self::actWithSession()}. They know nothing of how the host ends a
 * session. A host whose authenticator cannot end them returns false from
 * {@see self::supportsEndingSessions()}, and the same clauses then ask that it
 * throws and that every session stays as it was.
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

    #[Test]
    final public function endingTheSessionsOfAPersonRefusesEachOneAndNoOneElses(): void
    {
        [$person, $another] = $this->twoPeople();
        $first = $this->openSession($person);
        $second = $this->openSession($person);
        $other = $this->openSession($another);

        $this->actWithSession($other);

        if (!$this->supportsEndingSessions()) {
            $this->assertEndingThrows($person, false);
            $this->assertAccepted($first, $person);
            $this->assertAccepted($second, $person);
            $this->assertAccepted($other, $another);

            return;
        }

        $this->authenticator()->endAllSessions($person);

        $this->assertRefused($first);
        $this->assertRefused($second);
        $this->assertAccepted($other, $another);
        $this->assertAccepted($this->openSession($person), $person);
    }

    #[Test]
    final public function endingTheSessionsOfThePersonOfTheRequestEndsTheCurrentOneToo(): void
    {
        [$person] = $this->twoPeople();
        $current = $this->openSession($person);
        $second = $this->openSession($person);

        $this->actWithSession($current);

        if (!$this->supportsEndingSessions()) {
            $this->assertEndingThrows($person, false);
            $this->assertAccepted($current, $person);
            $this->assertAccepted($second, $person);

            return;
        }

        $this->authenticator()->endAllSessions($person);

        $this->assertRefused($current);
        $this->assertRefused($second);
    }

    #[Test]
    final public function keepingTheCurrentSessionEndsOnlyTheOthersOfThePerson(): void
    {
        [$person, $another] = $this->twoPeople();
        $current = $this->openSession($person);
        $second = $this->openSession($person);
        $other = $this->openSession($another);

        $this->actWithSession($current);

        if (!$this->supportsEndingSessions()) {
            $this->assertEndingThrows($person, true);
            $this->assertAccepted($current, $person);
            $this->assertAccepted($second, $person);
            $this->assertAccepted($other, $another);

            return;
        }

        $this->authenticator()->endAllSessions($person, true);

        $this->assertAccepted($current, $person);
        $this->assertRefused($second);
        $this->assertAccepted($other, $another);
    }

    #[Test]
    final public function keepingTheCurrentSessionKeepsNoneOfAnotherPerson(): void
    {
        [$person, $another] = $this->twoPeople();
        $first = $this->openSession($person);
        $current = $this->openSession($another);

        $this->actWithSession($current);

        if (!$this->supportsEndingSessions()) {
            $this->assertEndingThrows($person, true);
            $this->assertAccepted($first, $person);
            $this->assertAccepted($current, $another);

            return;
        }

        $this->authenticator()->endAllSessions($person, true);

        $this->assertRefused($first);
        $this->assertAccepted($current, $another);
    }

    /**
     * Sign the user `$id` in as one more browser would, next to the sessions
     * that are open, and answer a key that names the new session for
     * {@see self::actWithSession()}, such as its id or its cookie.
     */
    abstract protected function openSession(int|string $id): string;

    /**
     * Begin a new request that carries the session `$session`, which
     * {@see self::openSession()} opened, also when it was ended since. After
     * it, {@see self::authenticator()} answers for that request.
     */
    abstract protected function actWithSession(string $session): void;

    /**
     * Whether the host's authenticator can end the sessions of a person. The
     * default is true. A host that returns false throws from
     * `endAllSessions()`: it never returns as if it had ended them.
     */
    protected function supportsEndingSessions(): bool
    {
        return true;
    }

    /**
     * @return array{int, int}|array{string, string} two ids of a type the host declares
     */
    private function twoPeople(): array
    {
        return $this->supportsIntegerIds()
            ? [42, 43]
            : ['0190d5b4-7a33-7c2e-9f3e-5b7d2c1a8e44', '0190d5b4-7a33-7c2e-9f3e-5b7d2c1a8e45'];
    }

    private function assertAccepted(string $session, int|string $id): void
    {
        $this->actWithSession($session);

        $this->assertTrue($this->authenticator()->check(), 'the session must still be accepted');
        $this->assertSame($id, $this->identity($this->authenticator()));
        $this->assertNotNull($this->authenticator()->user());
        $this->assertSame(AccessOutcome::Granted, $this->decide(AccessRequirements::undeclared(Csrf::DEFAULT_ID)));
    }

    private function assertRefused(string $session): void
    {
        // user() first: it reads the record by itself, and must refuse too.
        $this->actWithSession($session);
        $this->assertNull($this->authenticator()->user(), 'an ended session must not answer its record');

        $this->actWithSession($session);
        $this->assertNull($this->authenticator()->id(), 'an ended session must not answer its id');
        $this->assertFalse($this->authenticator()->check());
        $this->assertSame(AccessOutcome::LoginRequired, $this->decide(AccessRequirements::undeclared(Csrf::DEFAULT_ID)));
    }

    private function assertEndingThrows(int|string $id, bool $keepCurrent): void
    {
        $thrown = null;

        try {
            $this->authenticator()->endAllSessions($id, $keepCurrent);
        } catch (Throwable $throwable) {
            $thrown = $throwable;
        }

        $this->assertNotNull($thrown, 'an authenticator that cannot end sessions must throw');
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
