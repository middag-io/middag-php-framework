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
use Middag\Framework\Tests\Persistence\Fixture\GadgetDatabase;
use Middag\Framework\Tests\Persistence\Fixture\ScopedGadget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FW-013: instance persistence never applies scopes. A model loaded across the
 * scope (an administrator reading another tenant's row) saves, deletes and
 * refreshes with one affected row.
 *
 * @internal
 */
#[CoversClass(Model::class)]
final class GlobalScopeInstanceTest extends TestCase
{
    protected function setUp(): void
    {
        Model::resetSlot();
        Model::setConnection(GadgetDatabase::create());
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function saveUpdatesTheRowOfAnotherTenant(): void
    {
        $row = $this->otherTenantRow();
        $row->name = 'c2';

        self::assertTrue($row->save());
        self::assertNotNull(ScopedGadget::query()->withoutGlobalScopes()->where('name', 'c2')->first(), 'the UPDATE matched its row');
    }

    #[Test]
    public function deleteRemovesTheRowOfAnotherTenant(): void
    {
        $row = $this->otherTenantRow();

        self::assertTrue($row->delete());
        self::assertSame(3, ScopedGadget::query()->withoutGlobalScopes()->count());
        self::assertNull(ScopedGadget::query()->withoutGlobalScopes()->find($row->getKey()));
    }

    #[Test]
    public function freshAndRefreshReadAcrossTheScope(): void
    {
        $row = $this->otherTenantRow();
        $row->newModelQuery()->where('name', 'c')->update(['name' => 'seen']);

        self::assertSame('seen', $row->fresh()->name);
        self::assertSame('seen', $row->refresh()->name);
    }

    #[Test]
    public function aMassQueryStillHonoursTheScopeWhileTheInstanceDoesNot(): void
    {
        $row = $this->otherTenantRow();

        self::assertSame(0, ScopedGadget::query()->where('id', $row->getKey())->update(['name' => 'nope']));
        self::assertSame(1, $row->newModelQuery()->where('id', $row->getKey())->update(['name' => 'yes']));
    }

    private function otherTenantRow(): ScopedGadget
    {
        $row = ScopedGadget::query()->withoutGlobalScopes()->where('name', 'c')->first();
        self::assertInstanceOf(ScopedGadget::class, $row);

        return $row;
    }
}
