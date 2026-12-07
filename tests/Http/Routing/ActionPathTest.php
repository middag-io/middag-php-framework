<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Routing;

use Attribute;
use LogicException;
use Middag\Framework\Http\Routing\ActionPath;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class ActionPathMarker {}

trait ActionPathNestedTrait
{
    public function nested(): void {}
}

trait ActionPathTrait
{
    use ActionPathNestedTrait;

    public function act(): void {}

    public function original(): void {}
}

class ActionPathParent
{
    use ActionPathTrait;

    public function act(): void {}
}

final class ActionPathChild extends ActionPathParent
{
    use ActionPathTrait {
        original as aliased;
    }

    public function act(): void {}
}

interface ActionPathMarkedInterface
{
    #[ActionPathMarker]
    public function act(): void;
}

final class ActionPathMarkedController implements ActionPathMarkedInterface
{
    public function act(): void {}
}

/**
 * The effective path of an action that the `#[Auth]`, `#[Csrf]` and
 * `#[Middleware]` readers walk: method declarations nearest first through
 * classes and traits, the class lineage, the body rule of an opt-out, and the
 * refusal of a protection attribute on an interface.
 *
 * @internal
 */
#[CoversClass(ActionPath::class)]
final class ActionPathTest extends TestCase
{
    #[Test]
    public function theMethodPrototypesRunFromTheConcreteClassThroughItsTraitsToTheParents(): void
    {
        $found = array_map(
            static fn (ReflectionMethod $method): string => $method->getDeclaringClass()->getShortName(),
            (new ActionPath())->methodPrototypes(new ReflectionClass(ActionPathChild::class), 'act'),
        );

        self::assertSame(['ActionPathChild', 'ActionPathTrait', 'ActionPathParent', 'ActionPathTrait'], $found);
    }

    #[Test]
    public function anAliasedTraitMethodIsFoundUnderItsAlias(): void
    {
        $found = (new ActionPath())->methodPrototypes(new ReflectionClass(ActionPathChild::class), 'aliased');

        // The copy the class holds under the alias, then the trait method it came from.
        self::assertCount(2, $found);
        self::assertSame(ActionPathChild::class, $found[0]->getDeclaringClass()->getName());
        self::assertSame('original', $found[1]->getName());
        self::assertSame(ActionPathTrait::class, $found[1]->getDeclaringClass()->getName());
    }

    #[Test]
    public function theClassLineageListsTheClassItsNestedTraitsThenEachParent(): void
    {
        $found = array_map(
            static fn (ReflectionClass $class): string => $class->getShortName(),
            (new ActionPath())->classLineage(new ReflectionClass(ActionPathChild::class)),
        );

        self::assertSame(['ActionPathChild', 'ActionPathTrait', 'ActionPathNestedTrait', 'ActionPathParent', 'ActionPathTrait', 'ActionPathNestedTrait'], $found);
    }

    #[Test]
    public function onlyAMethodTheClassWritesItselfIsDeclaredInItsBody(): void
    {
        $path = new ActionPath();
        $child = new ReflectionClass(ActionPathChild::class);

        self::assertTrue($path->declaredInBody($child->getMethod('act'), $child));
        self::assertFalse($path->declaredInBody($child->getMethod('nested'), $child), 'a method imported from a nested trait');
        self::assertFalse($path->declaredInBody($child->getMethod('aliased'), $child), 'a method imported under an alias');
        self::assertFalse($path->declaredInBody(new ReflectionMethod(ActionPathParent::class, 'act'), $child), 'a method of a parent class');
    }

    #[Test]
    public function aProtectionAttributeOnAnInterfaceIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Interface ' . ActionPathMarkedInterface::class . ' declares #[ActionPathMarker]');

        (new ActionPath())->refuseInterfaceAttribute(ActionPathMarkedController::class, 'act', ActionPathMarker::class);
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aControllerWithoutTheAttributeOnAnInterfacePasses(): void
    {
        (new ActionPath())->refuseInterfaceAttribute(ActionPathChild::class, 'act', ActionPathMarker::class);
    }
}
