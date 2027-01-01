<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence;

use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Collection;
use Middag\Framework\Persistence\Event\Created;
use Middag\Framework\Persistence\Event\Creating;
use Middag\Framework\Persistence\Event\Deleted;
use Middag\Framework\Persistence\Event\Deleting;
use Middag\Framework\Persistence\Event\ModelEvent;
use Middag\Framework\Persistence\Event\Retrieved;
use Middag\Framework\Persistence\Event\Saved;
use Middag\Framework\Persistence\Event\Saving;
use Middag\Framework\Persistence\Event\Updated;
use Middag\Framework\Persistence\Event\Updating;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Persistence\Fixture\Gadget;
use Middag\Framework\Tests\Persistence\Fixture\GadgetDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * FW-013 Model events, mirroring Laravel's
 * `Illuminate\Database\Eloquent\Concerns\HasEvents`.
 *
 * @internal
 */
#[CoversClass(Model::class)]
final class ModelEventsTest extends TestCase
{
    private PdoConnectionAdapter $adapter;

    private EventDispatcher $dispatcher;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        Model::resetSlot();
        $this->adapter = GadgetDatabase::create();
        Model::setConnection($this->adapter);
        $this->dispatcher = new EventDispatcher();
        Model::setEventDispatcher($this->dispatcher);
        $this->log = [];

        foreach ([Saving::class, Saved::class, Creating::class, Created::class, Updating::class, Updated::class, Deleting::class, Deleted::class, Retrieved::class] as $class) {
            $this->dispatcher->addListener($class, function (ModelEvent $event): void {
                $this->log[] = (new ReflectionClass($event))->getShortName();
            });
        }
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function insertUpdateAndDeleteFireInLaravelsOrder(): void
    {
        $gadget = new Gadget(['name' => 'x']);
        self::assertTrue($gadget->save());
        self::assertSame(['Saving', 'Creating', 'Created', 'Saved'], $this->log);

        $this->log = [];
        $gadget->name = 'y';
        self::assertTrue($gadget->save());
        self::assertSame(['Saving', 'Updating', 'Updated', 'Saved'], $this->log);

        $this->log = [];
        self::assertTrue($gadget->delete());
        self::assertSame(['Deleting', 'Deleted'], $this->log);
    }

    #[Test]
    public function createFirstOrCreateAndUpdateOrCreateGoThroughSave(): void
    {
        Gadget::create(['name' => 'made']);
        self::assertSame(['Saving', 'Creating', 'Created', 'Saved'], $this->log);

        $this->log = [];
        Gadget::firstOrCreate(['name' => 'brand-new']);
        self::assertContains('Creating', $this->log);

        $this->log = [];
        Gadget::updateOrCreate(['name' => 'brand-new'], ['active' => 0]);
        self::assertSame(['Saving', 'Updating', 'Updated', 'Saved'], array_values(array_filter($this->log, static fn (string $e): bool => $e !== 'Retrieved')));
    }

    #[Test]
    public function retrievedFiresOncePerHydratedModelAndCannotCancel(): void
    {
        $models = Gadget::all();

        self::assertCount(4, $models);
        self::assertSame(['Retrieved', 'Retrieved', 'Retrieved', 'Retrieved'], $this->log);
    }

    #[Test]
    public function retrievedIsSilentUnderWithoutEvents(): void
    {
        Model::withoutEvents(static fn (): Collection => Gadget::all());

        self::assertSame([], $this->log);
    }

    #[Test]
    public function retrievedCostsOneListenerLookupPerQueryAndNothingPerRow(): void
    {
        $counting = new class extends EventDispatcher {
            public int $lookups = 0;

            public function hasListeners(?string $eventName = null): bool
            {
                ++$this->lookups;

                return parent::hasListeners($eventName);
            }
        };
        Model::unsetEventDispatcher();
        Model::setEventDispatcher($counting);

        Gadget::all();
        self::assertSame(1, $counting->lookups, 'one lookup for four rows, and no listener means no dispatch');
    }

    #[Test]
    public function savingReturningFalsePreventsTheInsert(): void
    {
        Gadget::saving(static fn (): bool => false);

        $gadget = new Gadget(['name' => 'blocked']);

        self::assertFalse($gadget->save());
        self::assertFalse($gadget->exists());
        self::assertSame(4, Gadget::query()->count(), 'no row was inserted');
        self::assertNotContains('Creating', $this->log, 'a cancelled saving stops the sequence');
    }

    #[Test]
    public function creatingWithCancelPreventsTheInsertAndStopsLaterListeners(): void
    {
        $this->dispatcher->addListener(Creating::class, static function (Creating $event): void {
            $event->cancel();
        }, 10);
        $laterRan = false;
        $this->dispatcher->addListener(Creating::class, static function () use (&$laterRan): void {
            $laterRan = true;
        }, -10);

        self::assertFalse((new Gadget(['name' => 'blocked']))->save());
        self::assertSame(4, Gadget::query()->count());
        self::assertFalse($laterRan, 'propagation stops at a cancelled event');
        self::assertNotContains('Created', $this->log);
    }

    #[Test]
    public function updatingWithCancelPreventsTheUpdateAndSkipsUpdatedAndSaved(): void
    {
        $this->dispatcher->addListener(Updating::class, static function (Updating $event): void {
            $event->cancel();
        }, 10);
        $laterRan = false;
        $this->dispatcher->addListener(Updating::class, static function () use (&$laterRan): void {
            $laterRan = true;
        }, -10);

        $gadget = Gadget::find(1);
        self::assertNotNull($gadget);
        $this->log = [];
        $gadget->name = 'changed';

        self::assertFalse($gadget->save());
        self::assertSame('a', Gadget::find(1)?->name, 'the row keeps its value');
        self::assertFalse($laterRan, 'propagation stops at a cancelled event');
        // The logging listener runs after the cancelling one, so the sequence ends at Saving.
        self::assertSame(['Saving'], array_values(array_filter($this->log, static fn (string $e): bool => $e !== 'Retrieved')));
    }

    #[Test]
    public function updatingReturningFalsePreventsTheUpdate(): void
    {
        Gadget::updating(static fn (): bool => false);

        $gadget = Gadget::find(2);
        self::assertNotNull($gadget);
        $this->log = [];
        $gadget->name = 'changed';

        self::assertFalse($gadget->save());
        self::assertSame('b', Gadget::find(2)?->name);
        self::assertNotContains('Updated', $this->log);
        self::assertNotContains('Saved', $this->log);
    }

    #[Test]
    public function aListenerReturningFalseOnAnEdEventIsIgnored(): void
    {
        Gadget::created(static fn (): bool => false);
        Gadget::deleted(static fn (): bool => false);

        $gadget = new Gadget(['name' => 'kept']);
        self::assertTrue($gadget->save());
        self::assertTrue($gadget->exists());
        self::assertTrue($gadget->delete());
    }

    #[Test]
    public function aDeleteThatRemovedNoRowAnswersFalseAndFiresNoDeleted(): void
    {
        $first = Gadget::findOrFail(1);
        $second = Gadget::findOrFail(1);
        self::assertTrue($first->delete());

        $this->log = [];
        self::assertFalse($second->delete());
        self::assertSame(['Deleting'], $this->log);
        self::assertFalse($second->exists(), 'The record is gone, whoever removed it.');
    }

    #[Test]
    public function deletingCanBeCancelledAndKeepsTheRow(): void
    {
        Gadget::deleting(static fn (): bool => false);

        $gadget = Gadget::find(1);
        self::assertFalse($gadget->delete());
        self::assertNotNull(Gadget::find(1));
        self::assertNotContains('Deleted', $this->log);
    }

    #[Test]
    public function saveQuietlyFiresNothing(): void
    {
        self::assertTrue((new Gadget(['name' => 'quiet']))->saveQuietly());

        self::assertSame([], $this->log);
        self::assertSame(5, Gadget::query()->withoutGlobalScopes()->count());
    }

    #[Test]
    public function massUpdateAndMassDeleteFireNothing(): void
    {
        $this->log = [];

        self::assertSame(2, Gadget::query()->where('tenant', 2)->update(['active' => 0]));
        self::assertSame(2, Gadget::query()->where('tenant', 2)->delete());

        self::assertSame([], $this->log, 'no model is loaded, so no event fires');
    }

    #[Test]
    public function withNoDispatcherAModelPersistsWithoutEvents(): void
    {
        Model::unsetEventDispatcher();

        self::assertTrue((new Gadget(['name' => 'plain']))->save());
        self::assertSame([], $this->log);
    }

    #[Test]
    public function theDocblocksCiteLaravelsHasEvents(): void
    {
        $doc = (string) (new ReflectionMethod(Model::class, 'saveQuietly'))->getDocComment();

        self::assertStringContainsString('HasEvents', (string) (new ReflectionClass(Model::class))->getDocComment());
        self::assertStringContainsString('saveQuietly', $doc);
        self::assertStringContainsString('HasEvents', (string) (new ReflectionMethod(Model::class, 'withoutEvents'))->getDocComment());
    }
}
