<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence;

use LogicException;
use Middag\Framework\Persistence\Event\Creating;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Persistence\Fixture\ComponentAModel;
use Middag\Framework\Tests\Persistence\Fixture\ComponentAOrder;
use Middag\Framework\Tests\Persistence\Fixture\Gadget;
use Middag\Framework\Tests\Persistence\Fixture\GadgetDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * FW-013 registration: per-class helpers, observers, flush, dispatcher rules.
 *
 * @internal
 */
#[CoversClass(Model::class)]
final class ModelEventRegistrationTest extends TestCase
{
    protected function setUp(): void
    {
        Model::resetSlot();
        ComponentAModel::resetSlot();
        $adapter = GadgetDatabase::create();
        Model::setConnection($adapter);
        ComponentAModel::setConnection($adapter);
        Model::setEventDispatcher(new EventDispatcher());
        ComponentAModel::setEventDispatcher(new EventDispatcher());
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
        ComponentAModel::resetSlot();
    }

    #[Test]
    public function aHelperFiresForTheExactClassOnly(): void
    {
        $seen = [];
        Gadget::creating(static function (Gadget $m) use (&$seen): void {
            $seen[] = $m::class;
        });

        (new Gadget(['name' => 'x']))->save();
        (new ProbeGadget(['name' => 'y']))->save();

        self::assertSame([Gadget::class], $seen, 'a subclass is not the exact class');
    }

    #[Test]
    public function aHelperOnAnAbstractBaseNeverRuns(): void
    {
        $ran = false;
        ComponentAModel::creating(static function () use (&$ran): void {
            $ran = true;
        });

        $order = new ComponentAOrder();
        $order->setAttribute('name', 'o');
        self::assertTrue($order->save());
        self::assertFalse($ran);
    }

    #[Test]
    public function aListenerOnTheEventClassHearsEveryModelOfTheComponent(): void
    {
        $seen = [];
        ComponentAModel::getEventDispatcher()->addListener(Creating::class, static function (Creating $e) use (&$seen): void {
            if ($e->model instanceof ComponentAModel) {
                $seen[] = $e->model::class;
            }
        });

        $order = new ComponentAOrder();
        $order->setAttribute('name', 'o');
        $order->save();

        self::assertSame([ComponentAOrder::class], $seen);
    }

    #[Test]
    public function prioritiesOrderTheListeners(): void
    {
        $order = [];
        $dispatcher = Model::getEventDispatcher();
        $dispatcher->addListener(Creating::class, static function () use (&$order): void {
            $order[] = 'low';
        }, -5);
        $dispatcher->addListener(Creating::class, static function () use (&$order): void {
            $order[] = 'high';
        }, 5);
        Gadget::creating(static function () use (&$order): void {
            $order[] = 'helper';
        });

        (new Gadget(['name' => 'x']))->save();

        self::assertSame(['high', 'helper', 'low'], $order);
    }

    #[Test]
    public function observeRegistersOneMethodPerEventAndFalseCancels(): void
    {
        $observer = new class {
            /** @var list<string> */
            public array $calls = [];

            public function creating(Model $m): bool
            {
                $this->calls[] = 'creating';

                return false;
            }

            public function saving(Model $m): void
            {
                $this->calls[] = 'saving';
            }
        };
        Gadget::observe($observer);

        self::assertFalse((new Gadget(['name' => 'x']))->save());
        self::assertSame(['saving', 'creating'], $observer->calls);
    }

    #[Test]
    public function flushRemovesExactlyTheWrappersOfThatClass(): void
    {
        $hits = 0;
        Gadget::creating(static function () use (&$hits): void {
            ++$hits;
        });
        $direct = 0;
        Model::getEventDispatcher()->addListener(Creating::class, static function () use (&$direct): void {
            ++$direct;
        });

        Gadget::flushEventListeners();
        (new Gadget(['name' => 'x']))->save();

        self::assertSame(0, $hits);
        self::assertSame(1, $direct, 'a listener registered directly is untouched');
    }

    #[Test]
    public function dispatcherRules(): void
    {
        Model::unsetEventDispatcher();

        try {
            Gadget::creating(static fn (): null => null);
            self::fail('a helper without a dispatcher must throw');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('Model::setEventDispatcher()', $logicException->getMessage());
        }

        $psrOnly = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event;
            }
        };
        Model::setEventDispatcher($psrOnly);

        $this->expectException(LogicException::class);
        Gadget::saving(static fn (): null => null);
    }

    #[Test]
    public function withNoDispatcherAModelFiresNothing(): void
    {
        Model::unsetEventDispatcher();

        self::assertTrue((new Gadget(['name' => 'x']))->save());
    }
}

/**
 * @internal
 */
final class ProbeGadget extends Gadget {}
