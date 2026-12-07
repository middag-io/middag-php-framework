<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Attribute;

use InvalidArgumentException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessOutcome;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Tests\Http\Support\CsrfHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `#[Csrf]`: the opt-out skips the check and never starts the session, the id
 * picks the token, the method beats the class, an opt-out on an ancestor or in
 * a trait is ignored, and a closure carries its own declaration.
 *
 * @internal
 */
#[CoversClass(Csrf::class)]
final class CsrfTest extends TestCase
{
    #[Test]
    public function theDefaultsAreTheComponentIdAndNoOptOut(): void
    {
        $csrf = new Csrf();

        self::assertNull($csrf->id, 'no id means the component default id');
        self::assertFalse($csrf->disabled);
    }

    #[Test]
    public function anEmptyIdIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Csrf(id: '');
    }

    #[Test]
    public function aRouteWithoutTheAttributeIsCheckedWithTheDefaultId(): void
    {
        $requirements = (new AccessRequirementReader())->forAction(CsrfOwn::class, 'plain');

        self::assertFalse($requirements->csrfExempt);
        self::assertSame('middag', $requirements->csrfTokenId);
    }

    #[Test]
    public function disabledSkipsTheCheckAndNeverStartsTheSession(): void
    {
        $harness = new CsrfHarness();
        $gate = $this->gate($harness);
        $reader = new AccessRequirementReader();

        $exempt = $reader->forAction(CsrfOwn::class, 'hook');
        self::assertTrue($exempt->csrfExempt);
        self::assertSame(AccessOutcome::Granted, $gate->decide($exempt, $harness->request('POST')));
        self::assertFalse($harness->session->isStarted(), 'an opted-out route never touches the session through CSRF');

        $checked = $reader->forAction(CsrfOwn::class, 'plain');
        self::assertSame(AccessOutcome::CsrfRejected, $gate->decide($checked, $harness->request('POST')));
    }

    #[Test]
    public function theIdMakesTheRouteCheckThatToken(): void
    {
        $harness = new CsrfHarness();
        $gate = $this->gate($harness);
        $requirements = (new AccessRequirementReader())->forAction(CsrfOwn::class, 'delete');

        self::assertSame('delete_user', $requirements->csrfTokenId);
        self::assertFalse($requirements->csrfExempt);

        self::assertSame(AccessOutcome::CsrfRejected, $gate->decide($requirements, $harness->signed('middag')), 'the token of another id');
        self::assertSame(AccessOutcome::Granted, $gate->decide($requirements, $harness->signed('delete_user')));
    }

    #[Test]
    public function theMethodBeatsTheClass(): void
    {
        $reader = new AccessRequirementReader();

        self::assertSame('class_id', $reader->forAction(CsrfOnClass::class, 'inherits')->csrfTokenId);
        self::assertSame('method_id', $reader->forAction(CsrfOnClass::class, 'overrides')->csrfTokenId);
    }

    #[Test]
    public function anOptOutOnTheConcreteClassOrOnItsOwnMethodCounts(): void
    {
        $reader = new AccessRequirementReader();

        self::assertTrue($reader->forAction(CsrfExemptClass::class, 'anything')->csrfExempt, 'on the class');
        self::assertTrue($reader->forAction(CsrfOwn::class, 'hook')->csrfExempt, 'on a method the class declares');
    }

    #[Test]
    public function anAncestorOrTraitOptOutIsIgnored(): void
    {
        $reader = new AccessRequirementReader();

        // The ancestor opts out on the class and on the method; the descendant
        // inherits the method and keeps its check.
        self::assertFalse($reader->forAction(CsrfExemptChild::class, 'anything')->csrfExempt, 'an opt-out on the ancestor class');
        self::assertFalse($reader->forAction(CsrfExemptChild::class, 'hook')->csrfExempt, 'an inherited method that opts out');

        // A method that comes from a trait.
        self::assertFalse($reader->forAction(CsrfFromTrait::class, 'traitHook')->csrfExempt, 'an opt-out in a trait');

        // The descendant that redeclares the method owns the declaration.
        self::assertTrue($reader->forAction(CsrfExemptChild::class, 'redeclared')->csrfExempt);

        // The check really runs for the inherited route.
        $harness = new CsrfHarness();
        self::assertSame(
            AccessOutcome::CsrfRejected,
            $this->gate($harness)->decide($reader->forAction(CsrfExemptChild::class, 'hook'), $harness->request('POST')),
        );
    }

    #[Test]
    public function aClosureCanCarryTheAttribute(): void
    {
        $reader = new AccessRequirementReader();

        $exempt = $reader->forCallable(#[Csrf(disabled: true)] static fn (): null => null);
        self::assertTrue($exempt->csrfExempt);

        $withId = $reader->forCallable(#[Csrf(id: 'from_closure')] static fn (): null => null);
        self::assertFalse($withId->csrfExempt);
        self::assertSame('from_closure', $withId->csrfTokenId);

        $none = $reader->forCallable(static fn (): null => null);
        self::assertFalse($none->csrfExempt);
        self::assertSame('middag', $none->csrfTokenId);
    }

    private function gate(CsrfHarness $harness): AccessGate
    {
        return new AccessGate(null, null, AccessDefault::Public, null, $harness->verifier, true);
    }
}

/**
 * @internal
 */
final class CsrfOwn
{
    public function plain(): void {}

    #[Csrf(disabled: true)]
    public function hook(): void {}

    #[Csrf(id: 'delete_user')]
    public function delete(): void {}
}

/**
 * @internal
 */
#[Csrf(id: 'class_id')]
final class CsrfOnClass
{
    public function inherits(): void {}

    #[Csrf(id: 'method_id')]
    public function overrides(): void {}
}

/**
 * @internal
 */
#[Csrf(disabled: true)]
final class CsrfExemptClass
{
    public function anything(): void {}
}

/**
 * @internal
 */
#[Csrf(disabled: true)]
#[Auth(login: false)]
class CsrfExemptParent
{
    #[Csrf(disabled: true)]
    public function hook(): void {}

    public function anything(): void {}

    #[Csrf(disabled: true)]
    public function redeclared(): void {}
}

/**
 * @internal
 */
final class CsrfExemptChild extends CsrfExemptParent
{
    #[Csrf(disabled: true)]
    public function redeclared(): void {}
}

/**
 * @internal
 */
trait CsrfOptOutTrait
{
    #[Csrf(disabled: true)]
    public function traitHook(): void {}
}

/**
 * @internal
 */
final class CsrfFromTrait
{
    use CsrfOptOutTrait;
}
