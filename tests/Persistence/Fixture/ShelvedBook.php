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

use Middag\Framework\Persistence\Collection;
use Middag\Framework\Persistence\Model;

/**
 * A book whose collections are {@see Shelf}s (the newCollection() hook).
 *
 * @internal
 */
final class ShelvedBook extends Model
{
    protected string $table = 'books';

    /** @var list<string> */
    protected array $fillable = ['writer_id', 'title'];

    /** @var array<string, string> */
    protected array $casts = ['id' => 'int', 'writer_id' => 'int'];

    public function newCollection(array $models = []): Collection
    {
        return new Shelf($models);
    }
}
