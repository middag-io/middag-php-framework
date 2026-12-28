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
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Exception\MiddagNotFoundException;
use Middag\Framework\Persistence\Collection;
use Middag\Framework\Persistence\Event\Retrieved;
use Middag\Framework\Persistence\Event\Saving;
use Middag\Framework\Persistence\Internal\ReadFilter;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Persistence\Query\QueryBuilder;
use Middag\Framework\Persistence\Scope\Scope;
use Middag\Framework\Persistence\SingleConnectionResolver;
use Middag\Framework\Tests\Persistence\Fixture\Gadget;
use Middag\Framework\Tests\Persistence\Fixture\GadgetDatabase;
use Middag\Framework\Tests\Persistence\Fixture\PrefixCast;
use Middag\Framework\Tests\Persistence\Fixture\Shelf;
use Middag\Framework\Tests\Persistence\Fixture\ShelvedBook;
use Middag\Framework\Tests\Tooling\ProvesMethod;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Throwable;

/**
 * One test per public method of {@see Model}, against Laravel's
 * `Illuminate\Database\Eloquent\Model` semantics (FW-013). The
 * `PersistenceContractCoverageTest` asserts that no public method is missing.
 *
 * @internal
 */
#[CoversClass(Model::class)]
final class ModelContractTest extends TestCase
{
    private ConnectionAdapterInterface $db;

    protected function setUp(): void
    {
        Model::resetSlot();
        $this->db = GadgetDatabase::create();
        Model::setConnection($this->db);
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    #[ProvesMethod(Model::class, '__construct')]
    public function constructFillsOnlyFillableAttributes(): void
    {
        $gadget = new Gadget(['name' => 'x', 'id' => 99]);

        self::assertSame('x', $gadget->getAttribute('name'));
        self::assertNull($gadget->getAttribute('id'));
    }

    #[Test]
    #[ProvesMethod(Model::class, 'getDirty')]
    public function getDirtyListsTheAttributesChangedSinceTheRead(): void
    {
        $gadget = Gadget::findOrFail(1);
        $gadget->name = 'x';
        $gadget->tenant = (int) $gadget->getOriginal('tenant');

        self::assertSame(['name' => 'x'], $gadget->getDirty());
    }

    #[Test]
    #[ProvesMethod(Model::class, 'isDirty')]
    public function isDirtyAnswersForTheModelOrOneAttribute(): void
    {
        $gadget = Gadget::findOrFail(1);
        self::assertFalse($gadget->isDirty());

        $gadget->name = 'x';

        self::assertTrue($gadget->isDirty());
        self::assertTrue($gadget->isDirty('name'));
        self::assertFalse($gadget->isDirty('tenant'));
    }

    #[Test]
    #[ProvesMethod(Model::class, 'getOriginal')]
    public function getOriginalReturnsTheReadValues(): void
    {
        $gadget = Gadget::findOrFail(1);
        $gadget->name = 'x';

        self::assertSame('a', $gadget->getOriginal('name'));
        self::assertSame('a', $gadget->getOriginal()['name']);
        self::assertNull($gadget->getOriginal('missing'));
    }

    #[Test]
    #[ProvesMethod(Model::class, 'syncOriginal')]
    public function syncOriginalMakesTheCurrentAttributesTheOriginal(): void
    {
        $gadget = Gadget::findOrFail(1);
        $gadget->name = 'x';

        self::assertSame($gadget, $gadget->syncOriginal());
        self::assertFalse($gadget->isDirty());
        self::assertSame('x', $gadget->getOriginal('name'));
    }

    #[Test]
    #[ProvesMethod(Model::class, '__get')]
    public function getReadsAttributesAndLazyRelations(): void
    {
        self::assertSame('a', Gadget::findOrFail(1)->name);
        self::assertNull((new Gadget())->missing);
    }

    #[Test]
    #[ProvesMethod(Model::class, '__set')]
    public function setWritesAnAttribute(): void
    {
        $gadget = new Gadget();
        $gadget->name = 'z';

        self::assertSame('z', $gadget->getAttribute('name'));
    }

    #[Test]
    #[ProvesMethod(Model::class, '__isset')]
    public function issetIsTrueForAPresentAttributeOnly(): void
    {
        $gadget = Gadget::findOrFail(1);

        self::assertTrue(isset($gadget->name));
        self::assertFalse(isset($gadget->nothing));
    }

    #[Test]
    #[ProvesMethod(Model::class, '__callStatic')]
    public function callStaticForwardsToAFreshQuery(): void
    {
        self::assertSame(['c', 'd'], array_values(Gadget::whereIn('id', [3, 4])->orderBy('id')->pluck('name')));
    }

    #[Test]
    #[ProvesMethod(Model::class, 'setConnectionResolver')]
    #[ProvesMethod(Model::class, 'getConnectionResolver')]
    public function connectionResolverRoundTripsAndClears(): void
    {
        Model::resetSlot();
        $resolver = new SingleConnectionResolver($this->db);
        Model::setConnectionResolver($resolver);
        self::assertSame($resolver, Model::getConnectionResolver());

        Model::setConnectionResolver(null);
        self::assertNull(Model::getConnectionResolver());
    }

    #[Test]
    #[ProvesMethod(Model::class, 'setConnection')]
    #[ProvesMethod(Model::class, 'resolveConnection')]
    public function setConnectionIsWhatTheModelResolves(): void
    {
        self::assertSame($this->db, (new Gadget())->resolveConnection());

        Model::resetSlot();
        $this->expectException(LogicException::class);
        (new Gadget())->resolveConnection();
    }

    #[Test]
    #[ProvesMethod(Model::class, 'setCastResolver')]
    public function setCastResolverBuildsCastClassesFromTheContainerAndClears(): void
    {
        $container = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                return new PrefixCast('C:');
            }

            public function has(string $id): bool
            {
                return $id === PrefixCast::class;
            }
        };
        $model = new class extends Model {
            protected string $table = 'gadgets';

            protected array $casts = ['name' => PrefixCast::class];
        };

        Model::setCastResolver($container);
        $model->setAttribute('name', 'x');
        self::assertSame('C:x', $model->getAttribute('name'));

        Model::setCastResolver(null);
        $this->expectException(Throwable::class);
        (new $model())->setAttribute('name', 'y');
    }

    #[Test]
    #[ProvesMethod(Model::class, 'getEventDispatcher')]
    #[ProvesMethod(Model::class, 'setEventDispatcher')]
    #[ProvesMethod(Model::class, 'unsetEventDispatcher')]
    public function dispatcherRoundTripsAndUnsets(): void
    {
        self::assertNull(Model::getEventDispatcher());

        $dispatcher = new EventDispatcher();
        Model::setEventDispatcher($dispatcher);
        self::assertSame($dispatcher, Model::getEventDispatcher());

        Model::unsetEventDispatcher();
        self::assertNull(Model::getEventDispatcher());
    }

    #[Test]
    #[ProvesMethod(Model::class, 'resetSlot')]
    public function resetSlotDropsTheConnectionAndTheDispatcher(): void
    {
        Model::setEventDispatcher(new EventDispatcher());
        Model::resetSlot();

        self::assertNull(Model::getEventDispatcher());
        self::assertNull(Model::getConnectionResolver());
    }

    #[Test]
    #[ProvesMethod(Model::class, 'retrieved')]
    #[ProvesMethod(Model::class, 'saving')]
    #[ProvesMethod(Model::class, 'saved')]
    #[ProvesMethod(Model::class, 'creating')]
    #[ProvesMethod(Model::class, 'created')]
    #[ProvesMethod(Model::class, 'updating')]
    #[ProvesMethod(Model::class, 'updated')]
    #[ProvesMethod(Model::class, 'deleting')]
    #[ProvesMethod(Model::class, 'deleted')]
    public function everyEventHelperRegistersAListenerForItsEvent(): void
    {
        Model::setEventDispatcher(new EventDispatcher());

        $heard = [];
        foreach (['retrieved', 'saving', 'saved', 'creating', 'created', 'updating', 'updated', 'deleting', 'deleted'] as $name) {
            Gadget::{$name}(static function () use (&$heard, $name): void {
                $heard[] = $name;
            });
        }

        $gadget = new Gadget(['name' => 'e']);
        $gadget->save();
        $gadget->setAttribute('name', 'f');
        $gadget->save();
        $gadget->delete();
        Gadget::findOrFail(1);

        self::assertSame(['saving', 'creating', 'created', 'saved', 'saving', 'updating', 'updated', 'saved', 'deleting', 'deleted', 'retrieved'], $heard);
    }

    #[Test]
    #[ProvesMethod(Model::class, 'observe')]
    #[ProvesMethod(Model::class, 'flushEventListeners')]
    public function observeRegistersAndFlushRemoves(): void
    {
        Model::setEventDispatcher(new EventDispatcher());
        $observer = new class {
            public int $saving = 0;

            public function saving(): void
            {
                ++$this->saving;
            }
        };

        Gadget::observe($observer);
        (new Gadget(['name' => 'o']))->save();
        self::assertSame(1, $observer->saving);

        Gadget::flushEventListeners();
        (new Gadget(['name' => 'p']))->save();
        self::assertSame(1, $observer->saving);
    }

    #[Test]
    #[ProvesMethod(Model::class, 'withoutEvents')]
    public function withoutEventsSilencesAndReturnsTheCallbackResult(): void
    {
        $dispatcher = new EventDispatcher();
        Model::setEventDispatcher($dispatcher);
        $fired = 0;
        $dispatcher->addListener(Saving::class, static function () use (&$fired): void {
            ++$fired;
        });

        $result = Gadget::withoutEvents(static fn (): string => (new Gadget(['name' => 'q']))->save() ? 'saved' : 'no');

        self::assertSame('saved', $result);
        self::assertSame(0, $fired);
    }

    #[Test]
    #[ProvesMethod(Model::class, 'isListeningForRetrieved')]
    #[ProvesMethod(Model::class, 'fireRetrieved')]
    public function retrievedBookkeepingFollowsTheDispatcher(): void
    {
        $gadget = new Gadget();
        self::assertFalse($gadget->isListeningForRetrieved(), 'no dispatcher');

        $dispatcher = new EventDispatcher();
        Model::setEventDispatcher($dispatcher);

        $seen = 0;
        $dispatcher->addListener(Retrieved::class, static function () use (&$seen): void {
            ++$seen;
        });
        self::assertTrue($gadget->isListeningForRetrieved());

        $gadget->fireRetrieved();
        self::assertSame(1, $seen);
    }

    #[Test]
    #[ProvesMethod(Model::class, 'addGlobalScope')]
    #[ProvesMethod(Model::class, 'getGlobalScopes')]
    public function addGlobalScopeRegistersAndApplies(): void
    {
        $scope = new class implements Scope {
            public function apply(ModelQuery $query, Model $model): void
            {
                $query->where('tenant', 2);
            }
        };

        $returned = Gadget::addGlobalScope('tenant2', $scope);

        self::assertSame($scope, $returned);
        self::assertArrayHasKey('tenant2', Gadget::getGlobalScopes()[Gadget::class] ?? Gadget::getGlobalScopes());
        self::assertSame(2, Gadget::query()->count());
    }

    #[Test]
    #[ProvesMethod(Model::class, 'newQuery')]
    #[ProvesMethod(Model::class, 'newModelQuery')]
    #[ProvesMethod(Model::class, 'newQueryWithoutScopes')]
    #[ProvesMethod(Model::class, 'query')]
    public function entryPointsDifferOnlyInTheScopesTheyApply(): void
    {
        Gadget::addGlobalScope('tenant2', static function (ModelQuery $query): void {
            $query->where('tenant', 2);
        });
        $gadget = new Gadget();

        self::assertSame(2, $gadget->newQuery()->count());
        self::assertSame(2, Gadget::query()->count());
        self::assertSame(4, $gadget->newModelQuery()->count());
        self::assertSame(4, $gadget->newQueryWithoutScopes()->count());
    }

    #[Test]
    #[ProvesMethod(Model::class, 'readUnder')]
    public function aModelKeepsTheFilterItWasReadUnder(): void
    {
        $gadget = Gadget::findOrFail(1);
        $gadget->name = 'changed';
        $connection = $gadget->resolveConnection();
        $gadget->readUnder(ReadFilter::read(['tenant' => [
            static function (ModelQuery $query): void {
                $query->where('tenant', 2);
            },
            QueryBuilder::on($connection, 'gadgets')->where('tenant', 1),
        ]]));

        $this->expectException(MiddagNotFoundException::class);
        $gadget->save();
    }

    #[Test]
    #[ProvesMethod(Model::class, 'onConnection')]
    public function onConnectionQueriesAnotherConnection(): void
    {
        $other = GadgetDatabase::create();
        $other->execute("DELETE FROM gadgets WHERE name = 'a'");

        self::assertSame(3, Gadget::onConnection($other)->count());
        self::assertSame(4, Gadget::query()->count());
    }

    #[Test]
    #[ProvesMethod(Model::class, 'find')]
    #[ProvesMethod(Model::class, 'findOrFail')]
    public function findReturnsNullAndFindOrFailThrows(): void
    {
        self::assertSame('b', Gadget::find(2)?->name);
        self::assertNull(Gadget::find(99));
        self::assertSame('c', Gadget::findOrFail(3)->name);

        $this->expectException(MiddagNotFoundException::class);
        Gadget::findOrFail(99);
    }

    #[Test]
    #[ProvesMethod(Model::class, 'all')]
    #[ProvesMethod(Model::class, 'newCollection')]
    public function allReturnsACollectionBuiltByTheNewCollectionHook(): void
    {
        $all = Gadget::all();

        self::assertInstanceOf(Collection::class, $all);
        self::assertCount(4, $all);
        self::assertSame(Collection::class, (new Gadget())->newCollection()::class);
        self::assertInstanceOf(Shelf::class, (new ShelvedBook())->newCollection());
    }

    #[Test]
    #[ProvesMethod(Model::class, 'first')]
    #[ProvesMethod(Model::class, 'where')]
    public function firstAndWhereAreStaticEntryPoints(): void
    {
        self::assertInstanceOf(Gadget::class, Gadget::first());
        self::assertSame('d', Gadget::where('name', 'd')->first()?->name);
        self::assertSame(2, Gadget::where('tenant', '>', 1)->count());
    }

    #[Test]
    #[ProvesMethod(Model::class, 'create')]
    #[ProvesMethod(Model::class, 'save')]
    public function createInsertsThroughSaveAndAssignsTheKey(): void
    {
        $gadget = Gadget::create(['name' => 'new']);

        self::assertTrue($gadget->exists());
        self::assertSame(5, (int) $gadget->getKey());
        self::assertSame(5, Gadget::query()->count());
    }

    #[Test]
    #[ProvesMethod(Model::class, 'firstOrNew')]
    #[ProvesMethod(Model::class, 'firstOrCreate')]
    #[ProvesMethod(Model::class, 'updateOrCreate')]
    public function theOrFamilyFollowsLaravel(): void
    {
        $new = Gadget::firstOrNew(['name' => 'zz']);
        self::assertFalse($new->exists());
        self::assertSame(4, Gadget::query()->count());

        $existing = Gadget::firstOrCreate(['name' => 'a']);
        self::assertTrue($existing->exists());
        self::assertSame(4, Gadget::query()->count());

        $created = Gadget::firstOrCreate(['name' => 'made'], ['tenant' => 3]);
        self::assertSame(3, (int) $created->getAttribute('tenant'));

        $updated = Gadget::updateOrCreate(['name' => 'a'], ['tenant' => 7]);
        self::assertSame(7, (int) Gadget::findOrFail(1)->getAttribute('tenant'));
        self::assertSame(1, (int) $updated->getKey());
    }

    #[Test]
    #[ProvesMethod(Model::class, 'load')]
    #[ProvesMethod(Model::class, 'setRelation')]
    #[ProvesMethod(Model::class, 'getRelation')]
    #[ProvesMethod(Model::class, 'relationLoaded')]
    public function relationBookkeeping(): void
    {
        $gadget = new Gadget();
        self::assertFalse($gadget->relationLoaded('peer'));

        self::assertSame($gadget, $gadget->setRelation('peer', 'x'));
        self::assertTrue($gadget->relationLoaded('peer'));
        self::assertSame('x', $gadget->getRelation('peer'));

        self::assertSame($gadget, $gadget->load());
    }

    #[Test]
    #[ProvesMethod(Model::class, 'fill')]
    #[ProvesMethod(Model::class, 'isFillable')]
    #[ProvesMethod(Model::class, 'isGuarded')]
    public function massAssignmentIsClosedLikeLaravel(): void
    {
        $gadget = new Gadget();
        $gadget->fill(['name' => 'f', 'id' => 50, 'unknown' => 1]);

        self::assertSame(['name' => 'f'], $gadget->getAttributes());
        self::assertTrue($gadget->isFillable('name'));
        self::assertFalse($gadget->isFillable('id'));
        self::assertTrue($gadget->isGuarded('id'), 'the default $guarded = [*] guards every key');

        $open = new class extends Model {
            protected string $table = 'gadgets';

            protected array $guarded = ['Secret'];
        };
        self::assertTrue($open->isGuarded('secret'), 'compared case-insensitively');
        self::assertFalse($open->isGuarded('name'));
        self::assertTrue($open->isFillable('name'));
        self::assertFalse($open->isFillable('secret'));
    }

    #[Test]
    #[ProvesMethod(Model::class, 'getHidden')]
    #[ProvesMethod(Model::class, 'getVisible')]
    #[ProvesMethod(Model::class, 'toArray')]
    #[ProvesMethod(Model::class, 'jsonSerialize')]
    public function hiddenAndVisibleShapeToArrayAndJson(): void
    {
        $model = new class(['name' => 'n', 'tenant' => 1]) extends Model {
            protected string $table = 'gadgets';

            protected array $fillable = ['name', 'tenant'];

            protected array $hidden = ['tenant'];
        };

        self::assertSame(['tenant'], $model->getHidden());
        self::assertSame([], $model->getVisible());
        self::assertSame(['name' => 'n'], $model->toArray());
        self::assertSame('{"name":"n"}', json_encode($model, JSON_THROW_ON_ERROR));
        self::assertSame(['name' => 'n'], $model->jsonSerialize());
    }

    #[Test]
    #[ProvesMethod(Model::class, 'setAttribute')]
    #[ProvesMethod(Model::class, 'getAttribute')]
    #[ProvesMethod(Model::class, 'getAttributes')]
    public function attributesRoundTrip(): void
    {
        $gadget = new Gadget();
        self::assertSame($gadget, $gadget->setAttribute('name', 'k'));
        self::assertSame('k', $gadget->getAttribute('name'));
        self::assertSame(['name' => 'k'], $gadget->getAttributes());
        self::assertNull($gadget->getAttribute('absent'));
    }

    #[Test]
    #[ProvesMethod(Model::class, 'getKey')]
    #[ProvesMethod(Model::class, 'getKeyName')]
    #[ProvesMethod(Model::class, 'getTable')]
    #[ProvesMethod(Model::class, 'getCreatedAtColumn')]
    #[ProvesMethod(Model::class, 'getUpdatedAtColumn')]
    public function identityAccessors(): void
    {
        $gadget = Gadget::findOrFail(2);

        self::assertSame(2, (int) $gadget->getKey());
        self::assertSame('id', $gadget->getKeyName());
        self::assertSame('gadgets', $gadget->getTable());
        self::assertSame('created_at', $gadget->getCreatedAtColumn());
        self::assertSame('updated_at', $gadget->getUpdatedAtColumn());
    }

    #[Test]
    #[ProvesMethod(Model::class, 'exists')]
    #[ProvesMethod(Model::class, 'newFromBuilder')]
    public function newFromBuilderHydratesAnExistingModel(): void
    {
        self::assertFalse((new Gadget())->exists());

        $gadget = (new Gadget())->newFromBuilder(['id' => 9, 'name' => 'h']);

        self::assertTrue($gadget->exists());
        self::assertSame('h', $gadget->getAttribute('name'));
    }

    #[Test]
    #[ProvesMethod(Model::class, 'saveQuietly')]
    public function saveQuietlyPersistsWithoutEvents(): void
    {
        $dispatcher = new EventDispatcher();
        Model::setEventDispatcher($dispatcher);
        $fired = 0;
        $dispatcher->addListener(Saving::class, static function () use (&$fired): void {
            ++$fired;
        });

        self::assertTrue((new Gadget(['name' => 'sq']))->saveQuietly());
        self::assertSame(0, $fired);
        self::assertSame(5, Gadget::query()->count());
    }

    #[Test]
    #[ProvesMethod(Model::class, 'delete')]
    public function deleteRemovesTheRowByKey(): void
    {
        self::assertTrue(Gadget::findOrFail(1)->delete());
        self::assertNull(Gadget::find(1));
        self::assertSame(3, Gadget::query()->count());
    }

    #[Test]
    #[ProvesMethod(Model::class, 'fresh')]
    #[ProvesMethod(Model::class, 'refresh')]
    public function freshReturnsACopyAndRefreshReloadsInPlace(): void
    {
        $gadget = Gadget::findOrFail(1);
        $this->db->execute("UPDATE gadgets SET name = 'changed' WHERE id = 1");

        self::assertSame('changed', $gadget->fresh()?->name);
        self::assertSame('a', $gadget->getAttribute('name'));

        self::assertSame($gadget, $gadget->refresh());
        self::assertSame('changed', $gadget->getAttribute('name'));
    }

    #[Test]
    #[ProvesMethod(Model::class, 'replicate')]
    public function replicateDropsTheKeyAndIsUnsaved(): void
    {
        $copy = Gadget::findOrFail(3)->replicate(['tenant']);

        self::assertFalse($copy->exists());
        self::assertNull($copy->getKey());
        self::assertArrayNotHasKey('tenant', $copy->getAttributes());
        self::assertSame('c', $copy->getAttribute('name'));
    }
}
