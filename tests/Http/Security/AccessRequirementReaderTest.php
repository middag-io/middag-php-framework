<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Security;

use Closure;
use LogicException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\AccessRequirements;
use Middag\Framework\Http\Security\AccessSource;
use Middag\Framework\Tests\Http\AuthResolutionTest;
use Middag\Framework\Tests\Http\Fixture\AccessReview\ClosureFactory;
use Middag\Framework\Tests\Http\Fixture\AccessReview\ContradictoryParent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The only reader of `#[Auth]`: repeatable declarations join, a closure is read
 * from its own attributes, and a first-class callable of an action reads as the
 * action. The path rules (opt-out, ancestors, traits) are covered by
 * {@see AuthResolutionTest}.
 *
 * @internal
 */
#[CoversClass(AccessRequirementReader::class)]
final class AccessRequirementReaderTest extends TestCase
{
    #[Test]
    public function twoDeclarationsOnOneTargetAreJoined(): void
    {
        $controller = new #[Auth(capabilities: ['class:a'])] #[Auth(capabilities: ['class:b'])] class {
            #[Auth(capabilities: ['method:a'])]
            #[Auth(capabilities: ['method:b'])]
            public function act(): void {}
        };

        $requirements = (new AccessRequirementReader())->forAction($controller, 'act');

        self::assertTrue($requirements->login);
        self::assertSame(AccessSource::Declared, $requirements->source);
        self::assertEqualsCanonicalizing(['method:a', 'method:b', 'class:a', 'class:b'], $requirements->capabilityKeys(), 'every declaration counts (AND), none replaces another');
    }

    #[Test]
    public function aClosureIsReadFromItsOwnAttributes(): void
    {
        $reader = new AccessRequirementReader();

        $protected = #[Auth(capabilities: ['closure:cap'])] static fn (): null => null;
        $public = #[Auth(login: false)] static fn (): null => null;
        $plain = static fn (): null => null;

        $requirements = $reader->forCallable($protected);
        self::assertSame(AccessSource::Declared, $requirements->source);
        self::assertSame(['closure:cap'], $requirements->capabilityKeys());

        self::assertSame(AccessSource::OptOut, $reader->forCallable($public)->source);
        self::assertSame(AccessSource::Undeclared, $reader->forCallable($plain)->source, 'an anonymous closure declares nothing, so the default decides');
    }

    #[Test]
    public function anOptOutNextToAProtectingDeclarationIsRefused(): void
    {
        $reader = new AccessRequirementReader();

        $closure = #[Auth(capabilities: ['x'])] #[Auth(login: false)] static fn (): null => null;
        $method = new class {
            #[Auth(capabilities: ['x'])]
            #[Auth(login: false)]
            public function act(): void {}
        };
        $class = new #[Auth(capabilities: ['x'])] #[Auth(login: false)] class {
            public function act(): void {}
        };
        $loginOnly = new class {
            #[Auth]
            #[Auth(login: false)]
            public function act(): void {}
        };

        foreach ([
            'closure' => static fn (): AccessRequirements => $reader->forCallable($closure),
            'method' => static fn (): AccessRequirements => $reader->forAction($method, 'act'),
            'class' => static fn (): AccessRequirements => $reader->forAction($class, 'act'),
            'a bare login next to an opt-out' => static fn (): AccessRequirements => $reader->forAction($loginOnly, 'act'),
            'first-class callable of the method' => static fn (): AccessRequirements => $reader->forCallable($method->act(...)),
        ] as $case => $read) {
            try {
                $read();
                self::fail($case . ' must be refused');
            } catch (LogicException $logicException) {
                self::assertStringContainsString('login: false', $logicException->getMessage(), $case);
            }
        }
    }

    #[Test]
    public function aSingleOptOutThatDeclaresACapabilityIsRefused(): void
    {
        $reader = new AccessRequirementReader();
        $closure = #[Auth(login: false, capabilities: ['x'])] static fn (): null => null;

        $this->expectException(LogicException::class);

        $reader->forCallable($closure);
    }

    #[Test]
    public function anOptOutNextToAProtectingDeclarationOnAnAncestorIsRefusedToo(): void
    {
        $child = new class extends ContradictoryParent {};

        $this->expectException(LogicException::class);

        (new AccessRequirementReader())->forAction($child, 'act');
    }

    #[Test]
    public function anAnonymousClosureInsideAProtectedClassReadsOnlyItsOwnAttributes(): void
    {
        $closure = (new ClosureFactory())->anonymous();

        self::assertSame(AccessSource::Undeclared, (new AccessRequirementReader())->forCallable($closure)->source, 'it inherits nothing from the class it was written in');
    }

    #[Test]
    public function aNamedFunctionIsReadFromItsOwnAttributes(): void
    {
        require_once __DIR__ . '/../Fixture/AccessReview/functions.php';

        self::assertSame(AccessSource::Undeclared, (new AccessRequirementReader())->forCallable('Middag\Framework\Tests\Http\Fixture\AccessReview\plainFunction')->source);
    }

    #[Test]
    public function aFirstClassCallableOfAnActionReadsAsTheAction(): void
    {
        $controller = new class {
            #[Auth(capabilities: ['action:cap'])]
            public function act(): void {}

            #[Auth(login: false)]
            public function open(): void {}
        };

        $reader = new AccessRequirementReader();

        self::assertSame(['action:cap'], $reader->forCallable($controller->act(...))->capabilityKeys());
        self::assertSame(AccessSource::OptOut, $reader->forCallable($controller->open(...))->source);
        self::assertSame(['action:cap'], $reader->forCallable($controller->act(...))->capabilityKeys());
        self::assertSame(['action:cap'], $reader->forCallable([$controller, 'act'])->capabilityKeys());
    }

    #[Test]
    public function anInvokableIsReadFromItsInvokeMethod(): void
    {
        $invokable = new class {
            #[Auth]
            public function __invoke(): void {}
        };

        self::assertSame(AccessSource::Declared, (new AccessRequirementReader())->forCallable($invokable)->source);
    }

    #[Test]
    public function aHandlerThatCannotBeReadIsRefused(): void
    {
        $this->expectException(LogicException::class);

        (new AccessRequirementReader())->forCallable(42);
    }
}
