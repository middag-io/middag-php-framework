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

use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\Relation\HasMany;
use Middag\Framework\Persistence\Scope\ScopedBy;
use Middag\Framework\Tests\Persistence\Fixture\ActiveScope;
use Middag\Framework\Tests\Persistence\Fixture\ComponentAModel;
use Middag\Framework\Tests\Persistence\Fixture\ComponentAOrder;
use Middag\Framework\Tests\Persistence\Fixture\Gadget;
use Middag\Framework\Tests\Persistence\Fixture\GadgetDatabase;
use Middag\Framework\Tests\Persistence\Fixture\InheritedScopedGadget;
use Middag\Framework\Tests\Persistence\Fixture\ListScopedGadget;
use Middag\Framework\Tests\Persistence\Fixture\RepeatScopedGadget;
use Middag\Framework\Tests\Persistence\Fixture\ScopedGadget;
use Middag\Framework\Tests\Persistence\Fixture\TenantScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FW-013 declaration: `#[ScopedBy]` on the class, `addGlobalScope()` on a base
 * that its subclasses inherit, and the per-component slot.
 *
 * @internal
 */
#[CoversClass(Model::class)]
#[CoversClass(ScopedBy::class)]
final class GlobalScopeDeclarationTest extends TestCase
{
    protected function setUp(): void
    {
        Model::resetSlot();
        ComponentAModel::resetSlot();
        $adapter = GadgetDatabase::create();
        Model::setConnection($adapter);
        ComponentAModel::setConnection($adapter);
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
        ComponentAModel::resetSlot();
    }

    #[Test]
    public function theAttributeDeclaresTheScopeOnTheClassWithNoBootStep(): void
    {
        self::assertSame([TenantScope::class], array_keys(ScopedGadget::getGlobalScopes()));
        self::assertSame([], Gadget::getGlobalScopes());
    }

    #[Test]
    public function theArrayFormDeclaresEveryListedScope(): void
    {
        self::assertSame([TenantScope::class, ActiveScope::class], array_keys(ListScopedGadget::getGlobalScopes()));
        self::assertSame(['a'], ListScopedGadget::query()->pluck('name'), 'tenant 1 and active: only row a');
    }

    #[Test]
    public function aRepeatedAttributeAppliesEachDeclaredScope(): void
    {
        self::assertSame([TenantScope::class, ActiveScope::class], array_keys(RepeatScopedGadget::getGlobalScopes()));
        self::assertSame(['a'], RepeatScopedGadget::query()->pluck('name'));
    }

    #[Test]
    public function aSubclassInheritsTheScopesDeclaredOnItsParent(): void
    {
        self::assertSame([TenantScope::class, ActiveScope::class], array_keys(InheritedScopedGadget::getGlobalScopes()));
        self::assertSame(['a'], InheritedScopedGadget::query()->pluck('name'));
        self::assertSame(4, Gadget::query()->count(), 'the unscoped base still sees every row');
    }

    #[Test]
    public function aScopeAddedOnABaseAppliesToItsSubclasses(): void
    {
        Gadget::addGlobalScope(new TenantScope(2));

        self::assertSame(2, (new Gadget())->newQuery()->count());
        self::assertArrayHasKey(TenantScope::class, ScopedGadget::getGlobalScopes());
    }

    #[Test]
    public function aScopeAddedToAComponentBaseStaysInThatComponentSlot(): void
    {
        ComponentAModel::addGlobalScope(new TenantScope(2));

        self::assertSame([TenantScope::class], array_keys(ComponentAOrder::getGlobalScopes()));
        self::assertSame([], Gadget::getGlobalScopes(), 'another slot is untouched');
        self::assertSame([], Model::getGlobalScopes());
    }

    #[Test]
    public function aScopeAppliesInRelationAndEagerLoadQueries(): void
    {
        $owner = new class extends Gadget {
            public function items(): HasMany
            {
                return $this->hasMany(ScopedGadget::class, 'tenant', 'tenant');
            }
        };

        $one = $owner->newModelQuery()->where('tenant', 1)->first();
        $two = $owner->newModelQuery()->where('tenant', 2)->first();
        self::assertNotNull($one);
        self::assertNotNull($two);

        // Lazy: the related query carries TenantScope (tenant = 1).
        self::assertCount(2, $one->items()->getResults());
        self::assertCount(0, $two->items()->getResults(), 'a tenant-2 parent finds no tenant-1-scoped child');

        // Eager: the same scope applies to the batched query.
        $loaded = $owner->newModelQuery()->orderBy('id')->with('items')->get();
        self::assertCount(2, $loaded[0]->getRelation('items'));
        self::assertCount(0, $loaded[2]->getRelation('items'));
    }

    #[Test]
    public function resetSlotDropsTheRegisteredScopesButNotTheAttribute(): void
    {
        Gadget::addGlobalScope(new TenantScope(2));
        Model::resetSlot();

        self::assertSame([], Gadget::getGlobalScopes());
        self::assertArrayHasKey(TenantScope::class, ScopedGadget::getGlobalScopes());
    }
}
