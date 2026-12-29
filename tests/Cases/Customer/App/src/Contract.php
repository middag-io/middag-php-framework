<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Customer\App\src;

use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\Relation\HasMany;
use Middag\Framework\Persistence\Scope\ScopedBy;

#[ScopedBy(CustomerScope::class)]
final class Contract extends Model
{
    protected string $table = 'contract';

    protected bool $incrementing = false;

    protected array $guarded = [];

    /** @return HasMany<Payment> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'contract');
    }
}
