<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus;

use InvalidArgumentException;
use Middag\Framework\Bus\Attribute\Delivery;
use Middag\Framework\Bus\DeliveryPolicy;
use Middag\Framework\Bus\Enum\OnLost;
use Middag\Framework\Tests\Bus\Fixture\Delivery\ChildOfHeldWork;
use Middag\Framework\Tests\Bus\Fixture\Delivery\HeldWork;
use Middag\Framework\Tests\Bus\Fixture\Delivery\ShortWork;
use Middag\Framework\Tests\Bus\Fixture\Delivery\SilentWork;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * @internal
 */
#[CoversClass(DeliveryPolicy::class)]
#[CoversClass(Delivery::class)]
final class DeliveryPolicyTest extends TestCase
{
    #[Test]
    public function aTypeThatSaysNothingRepeatsForThreeDaysAndIsNotDeclared(): void
    {
        $policy = DeliveryPolicy::of(new SilentWork());

        $this->assertSame(OnLost::Repeat, $policy->onLost);
        $this->assertSame(3 * 24 * 3600, $policy->deadlineSeconds);
        $this->assertFalse($policy->onLostDeclared);
    }

    #[Test]
    public function theAttributeOfTheClassIsRead(): void
    {
        $policy = DeliveryPolicy::of(HeldWork::class);

        $this->assertSame(OnLost::Hold, $policy->onLost);
        $this->assertSame(3600, $policy->deadlineSeconds);
        $this->assertTrue($policy->onLostDeclared);
    }

    #[Test]
    public function aSubclassTakesTheAttributeOfItsParent(): void
    {
        $this->assertSame(OnLost::Hold, DeliveryPolicy::of(new ChildOfHeldWork())->onLost);
    }

    #[Test]
    public function anAttributeWithOnlyTheTimeLeavesTheLostDeliveryNotDeclared(): void
    {
        $policy = DeliveryPolicy::of(ShortWork::class);

        $this->assertSame(OnLost::Repeat, $policy->onLost);
        $this->assertSame(60, $policy->deadlineSeconds);
        $this->assertFalse($policy->onLostDeclared);
    }

    #[Test]
    public function whatTheApplicationSaysComesBeforeTheAttributePartByPart(): void
    {
        $policy = DeliveryPolicy::of(HeldWork::class, [HeldWork::class => new Delivery(deadlineSeconds: 120)]);

        $this->assertSame(OnLost::Hold, $policy->onLost, 'the part the application left null still comes from the attribute');
        $this->assertSame(120, $policy->deadlineSeconds);
        $this->assertTrue($policy->onLostDeclared);
    }

    #[Test]
    public function whatTheApplicationSaysAboutALostDeliveryWinsOverTheAttribute(): void
    {
        $policy = DeliveryPolicy::of(HeldWork::class, [HeldWork::class => new Delivery(OnLost::Repeat)]);

        $this->assertSame(OnLost::Repeat, $policy->onLost, 'the type says to hold');
        $this->assertSame(3600, $policy->deadlineSeconds, 'the part the application left null');
        $this->assertTrue($policy->onLostDeclared);
    }

    #[Test]
    public function theApplicationDeclaresForATypeItCannotAnnotate(): void
    {
        $policy = DeliveryPolicy::of(new stdClass(), [stdClass::class => new Delivery(OnLost::Hold)]);

        $this->assertSame(OnLost::Hold, $policy->onLost);
        $this->assertSame(DeliveryPolicy::DEFAULT_DEADLINE_SECONDS, $policy->deadlineSeconds);
        $this->assertTrue($policy->onLostDeclared);
    }

    #[Test]
    public function aDeclarationForAParentAnswersForASubclassAndTheExactClassComesFirst(): void
    {
        $declared = [
            HeldWork::class => new Delivery(deadlineSeconds: 10),
            ChildOfHeldWork::class => new Delivery(deadlineSeconds: 20),
        ];

        $this->assertSame(20, DeliveryPolicy::of(ChildOfHeldWork::class, $declared)->deadlineSeconds);
        $this->assertSame(10, DeliveryPolicy::of(ChildOfHeldWork::class, [HeldWork::class => new Delivery(deadlineSeconds: 10)])->deadlineSeconds);
    }

    #[Test]
    public function aNameThatIsNoClassTakesTheDefault(): void
    {
        /** @phpstan-ignore argument.type (a name that is no class is the case under test) */
        $policy = DeliveryPolicy::of('No\Such\Message');

        $this->assertSame(OnLost::Repeat, $policy->onLost);
        $this->assertFalse($policy->onLostDeclared);
    }

    #[Test]
    public function theTotalTimeIsCountedFromTheFirstDispatch(): void
    {
        $policy = new DeliveryPolicy(deadlineSeconds: 100);

        $this->assertFalse($policy->isPastDeadline(1000, 1099));
        $this->assertTrue($policy->isPastDeadline(1000, 1100));
    }

    #[Test]
    public function aTotalTimeBelowOneSecondIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Delivery(deadlineSeconds: 0);
    }

    #[Test]
    public function aPolicyWithATotalTimeBelowOneSecondIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DeliveryPolicy(deadlineSeconds: 0);
    }
}
