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
use Middag\Framework\Persistence\Relation\BelongsTo;

/**
 * Serialization fixture: `isbn` is hidden on every item of a to-many relation.
 *
 * @internal
 */
final class SerialBook extends Model
{
    protected string $table = 'books';

    /** @var list<string> */
    protected array $hidden = ['isbn'];

    /** @var array<string, string> */
    protected array $casts = ['id' => 'int', 'writer_id' => 'int'];

    public function writer(): BelongsTo
    {
        return $this->belongsTo(SerialWriter::class, 'writer_id');
    }
}
