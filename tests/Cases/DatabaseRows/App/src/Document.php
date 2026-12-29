<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\DatabaseRows\App\src;

use Middag\Framework\Database\Attribute\Column;
use Middag\Framework\Database\Attribute\Index;
use Middag\Framework\Database\Attribute\Key;
use Middag\Framework\Database\Attribute\Table;
use Middag\Framework\Persistence\Model;

/** An amount is a whole number of cents, in the exact type of the library. */
#[Table('document')]
#[Column('id', 'varchar', length: 20, notnull: true)]
#[Column('customer', 'varchar', length: 20, notnull: true)]
#[Column('title', 'varchar', length: 100, notnull: true)]
#[Column('code', 'varchar', length: 20)]
#[Column('folder', 'varchar', length: 20)]
#[Column('amount', 'decimal', length: 18, decimals: 0)]
#[Column('currency', 'varchar', length: 3)]
#[Key('primary', ['id'], name: 'primary')]
#[Index('customer_code', ['customer', 'code'], unique: true)]
#[Key('foreign', ['folder'], name: 'folder', reftable: 'folder', reffields: ['id'])]
final class Document extends Model
{
    protected string $table = 'document';

    protected bool $incrementing = false;

    protected array $guarded = [];

    protected array $casts = ['amount' => 'decimal:0'];
}
