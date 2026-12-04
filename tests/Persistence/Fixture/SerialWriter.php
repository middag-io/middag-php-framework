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
use Middag\Framework\Persistence\Relation\HasOne;

/**
 * Serialization fixture: `secret` is hidden, and so is the `audit` relation.
 *
 * @internal
 */
final class SerialWriter extends Model
{
    protected string $table = 'writers';

    /** @var list<string> */
    protected array $hidden = ['secret', 'audit'];

    /** @var array<string, string> */
    protected array $casts = ['id' => 'int'];

    public function books(): HasMany
    {
        return $this->hasMany(SerialBook::class, 'writer_id');
    }

    public function audit(): HasOne
    {
        return $this->hasOne(SerialBook::class, 'writer_id');
    }
}
