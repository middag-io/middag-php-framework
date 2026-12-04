<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Auth;

use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Auth\DeclarationScope;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Auth\SessionCapabilityChecker;
use Middag\Framework\Http\Session\ArraySession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(SessionCapabilityChecker::class)]
final class SessionCapabilityCheckerTest extends TestCase
{
    #[Test]
    public function grantsAListedKeyInTheSystemScope(): void
    {
        $checker = $this->checkerFor(['reports.view']);

        $this->assertTrue($checker->isGranted(CapabilityRequirement::from('reports.view')));
        $this->assertFalse($checker->isGranted(CapabilityRequirement::from('reports.edit')));
    }

    #[Test]
    public function deniesAnAnonymousCaller(): void
    {
        $checker = new SessionCapabilityChecker(new SessionAuthenticator(new ArraySession()));

        $this->assertFalse($checker->isGranted(CapabilityRequirement::from('reports.view')));
    }

    #[Test]
    public function deniesDefinitionClassNullScopeAndNonSystemScope(): void
    {
        $checker = $this->checkerFor(['reports.view']);

        // Only a definition class: no key to look up.
        $this->assertFalse($checker->isGranted(new CapabilityRequirement(definitionClass: 'App\SomeDefinition')));

        // A refused (null) scope: an instance id with no level.
        $nullScope = CapabilityRequirement::from('reports.view', ['instanceid' => 5]);
        $this->assertNull($nullScope->scope());
        $this->assertFalse($checker->isGranted($nullScope));

        // A scope on another level.
        $course = CapabilityRequirement::from('reports.view', ['contextlevel' => 'course', 'instanceid' => 7]);
        $this->assertFalse($checker->isGranted($course));

        $declared = CapabilityRequirement::from('reports.view')->withDeclarationScope(new DeclarationScope('course', 7));
        $this->assertFalse($checker->isGranted($declared));
    }

    #[Test]
    public function deniesWhenTheSessionListsNoCapabilities(): void
    {
        $auth = new SessionAuthenticator(new ArraySession());
        $auth->login(1);

        $this->assertFalse((new SessionCapabilityChecker($auth))->isGranted(CapabilityRequirement::from('reports.view')));

        $auth->login(1, ['capabilities' => 'reports.view']);

        $this->assertFalse((new SessionCapabilityChecker($auth))->isGranted(CapabilityRequirement::from('reports.view')));
    }

    /**
     * @param list<string> $keys
     */
    private function checkerFor(array $keys): SessionCapabilityChecker
    {
        $auth = new SessionAuthenticator(new ArraySession());
        $auth->login(1, ['capabilities' => $keys]);

        return new SessionCapabilityChecker($auth);
    }
}
