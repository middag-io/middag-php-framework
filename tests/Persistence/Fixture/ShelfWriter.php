<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence\Fixture;

use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\Relation\HasMany;

/**
 * A writer whose books relation holds {@see ShelvedBook}s.
 *
 * @internal
 */
final class ShelfWriter extends Model
{
    protected string $table = 'writers';

    /** @var array<string, string> */
    protected array $casts = ['id' => 'int'];

    public function books(): HasMany
    {
        return $this->hasMany(ShelvedBook::class, 'writer_id');
    }
}
