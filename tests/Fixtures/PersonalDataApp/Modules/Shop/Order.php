<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\PersonalDataApp\Modules\Shop;

use Middag\Framework\Persistence\Model;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * @internal
 */
#[Exclude]
final class Order extends Model
{
    protected string $table = 'shop_orders';

    /** @var list<string> */
    protected array $fillable = ['person_id', 'product', 'address', 'invoice'];
}
