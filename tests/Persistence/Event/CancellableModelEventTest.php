<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence\Event;

use Middag\Framework\Persistence\Event\CancellableModelEvent;
use Middag\Framework\Persistence\Event\Creating;
use Middag\Framework\Persistence\Event\Deleting;
use Middag\Framework\Persistence\Event\Saving;
use Middag\Framework\Persistence\Event\Updating;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Persistence\Fixture\Gadget;
use Middag\Framework\Tests\Persistence\Fixture\GadgetDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\StoppableEventInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * An `-ing` event carries its cancellation: cancel() marks it cancelled and
 * stops propagation, so later listeners do not run and the operation stops
 * before any SQL.
 *
 * @internal
 */
#[CoversClass(CancellableModelEvent::class)]
final class CancellableModelEventTest extends TestCase
{
    private EventDispatcher $dispatcher;

    protected function setUp(): void
    {
        Model::resetSlot();
        Model::setConnection(GadgetDatabase::create());
        $this->dispatcher = new EventDispatcher();
        Model::setEventDispatcher($this->dispatcher);
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function theFourIngEventsAreCancellableAndStoppable(): void
    {
        foreach ([Saving::class, Creating::class, Updating::class, Deleting::class] as $class) {
            self::assertTrue(is_subclass_of($class, CancellableModelEvent::class), $class);
            self::assertTrue(is_subclass_of($class, StoppableEventInterface::class), $class);
        }
    }

    #[Test]
    public function cancelMarksTheEventAndStopsPropagation(): void
    {
        $event = new Creating(new Gadget(['name' => 'x']));

        self::assertFalse($event->isCancelled());
        self::assertFalse($event->isPropagationStopped());

        $event->cancel();

        self::assertTrue($event->isCancelled());
        self::assertTrue($event->isPropagationStopped());
    }

    #[Test]
    public function aCancelledCreatingStopsTheInsertAndTheLaterListeners(): void
    {
        $before = Gadget::query()->count();
        $later = false;
        $this->dispatcher->addListener(Creating::class, static fn (Creating $event) => $event->cancel(), 10);
        $this->dispatcher->addListener(Creating::class, static function () use (&$later): void {
            $later = true;
        }, 0);

        self::assertFalse((new Gadget(['name' => 'x']))->save());
        self::assertFalse($later, 'a listener after the cancel ran');
        self::assertSame($before, Gadget::query()->count(), 'a row was inserted');
    }
}
