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
use Middag\Framework\Http\Auth\SessionCapabilityChecker;
use Middag\Framework\Tests\Http\Support\ArrayCapabilitySource;
use Middag\Framework\Tests\Http\Support\StandaloneSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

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
    public function deniesAnAnonymousCallerAndDoesNotAskTheSource(): void
    {
        $source = new ArrayCapabilitySource([1 => ['reports.view']]);
        $checker = new SessionCapabilityChecker(StandaloneSession::authenticator(), $source);

        $this->assertFalse($checker->isGranted(CapabilityRequirement::from('reports.view')));
        $this->assertSame([], $source->asked);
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
    public function theListGivenToLoginGrantsNothingAndStaysReadable(): void
    {
        $authenticator = StandaloneSession::authenticator();
        $authenticator->login(1, ['capabilities' => ['reports.view']]);

        $checker = new SessionCapabilityChecker($authenticator, new ArrayCapabilitySource());

        $this->assertFalse($checker->isGranted(CapabilityRequirement::from('reports.view')));
        $this->assertSame(['reports.view'], $authenticator->user()['attributes']['capabilities'] ?? null);
    }

    #[Test]
    public function theSourceIsReadOnceInAMainRequestAndAgainInTheNext(): void
    {
        $source = new ArrayCapabilitySource([1 => ['reports.view']]);
        $stack = new RequestStack();
        $authenticator = StandaloneSession::authenticator();
        $authenticator->login(1);
        $checker = new SessionCapabilityChecker($authenticator, $source, $stack);
        $view = CapabilityRequirement::from('reports.view');

        $stack->push(new Request());
        $this->assertTrue($checker->isGranted($view));
        $this->assertFalse($checker->isGranted(CapabilityRequirement::from('reports.edit')));

        // A sub-request belongs to the same main request.
        $stack->push(new Request());
        $this->assertTrue($checker->isGranted($view));
        $stack->pop();
        $this->assertSame([1], $source->asked);

        $source->capabilities = [1 => []];
        $stack->pop();
        $stack->push(new Request());

        $this->assertFalse($checker->isGranted($view));
        $this->assertSame([1, 1], $source->asked);
    }

    #[Test]
    public function eachPersonOfOneRequestIsReadApart(): void
    {
        $source = new ArrayCapabilitySource([1 => ['reports.view'], 2 => []]);
        $stack = new RequestStack();
        $stack->push(new Request());

        $authenticator = StandaloneSession::authenticator();
        $checker = new SessionCapabilityChecker($authenticator, $source, $stack);
        $view = CapabilityRequirement::from('reports.view');

        $authenticator->login(1);
        $this->assertTrue($checker->isGranted($view));

        $authenticator->login(2);
        $this->assertFalse($checker->isGranted($view));
    }

    #[Test]
    public function withNoRequestTheSourceIsReadAtEachCall(): void
    {
        $source = new ArrayCapabilitySource([1 => ['reports.view']]);
        $authenticator = StandaloneSession::authenticator();
        $authenticator->login(1);
        $checker = new SessionCapabilityChecker($authenticator, $source, new RequestStack());

        $this->assertTrue($checker->isGranted(CapabilityRequirement::from('reports.view')));
        $source->capabilities = [];
        $this->assertFalse($checker->isGranted(CapabilityRequirement::from('reports.view')));
    }

    #[Test]
    public function anErrorOfTheSourcePropagatesAndNothingOldIsUsed(): void
    {
        $source = new ArrayCapabilitySource([1 => ['reports.view']]);
        $authenticator = StandaloneSession::authenticator();
        $authenticator->login(1, ['capabilities' => ['reports.view']]);
        $stack = new RequestStack();
        $stack->push(new Request());
        $checker = new SessionCapabilityChecker($authenticator, $source, $stack);
        $this->assertTrue($checker->isGranted(CapabilityRequirement::from('reports.view')));

        $source->down = true;
        $stack->pop();
        $stack->push(new Request());

        $this->expectException(RuntimeException::class);

        $checker->isGranted(CapabilityRequirement::from('reports.view'));
    }

    /**
     * @param list<string> $keys
     */
    private function checkerFor(array $keys): SessionCapabilityChecker
    {
        $authenticator = StandaloneSession::authenticator();
        $authenticator->login(1);

        return new SessionCapabilityChecker($authenticator, new ArrayCapabilitySource([1 => $keys]));
    }
}
