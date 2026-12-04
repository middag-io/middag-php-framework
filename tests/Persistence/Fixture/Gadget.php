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

/**
 * Test fixture: an unscoped model over `gadgets`, for the event tests.
 *
 * @internal
 */
class Gadget extends Model
{
    protected string $table = 'gadgets';

    /** @var list<string> */
    protected array $fillable = ['name', 'tenant', 'active'];
}
