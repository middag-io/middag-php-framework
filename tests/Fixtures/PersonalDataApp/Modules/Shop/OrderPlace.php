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

use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Privacy\PlaceErasure;

/**
 * The table of orders: the example of docs/personal-data.md.
 *
 * @internal
 */
final class OrderPlace implements PersonalDataPlaceInterface
{
    public static function name(): string
    {
        return 'shop.orders';
    }

    public function export(int|string $person): iterable
    {
        foreach ($this->ordersOf($person)->lazy() as $order) {
            yield [
                'product' => $order->getAttribute('product'),
                'address' => $order->getAttribute('address'),
                'invoice' => $order->getAttribute('invoice'),
            ];
        }
    }

    public function erase(int|string $person): PlaceErasure
    {
        $erased = $this->ordersOf($person)->whereNull('invoice')->delete();

        return PlaceErasure::of(erased: $erased)
            ->withKept(OrderKept::TaxLaw, $this->ordersOf($person)->count());
    }

    /**
     * @return ModelQuery<Order>
     */
    private function ordersOf(int|string $person): ModelQuery
    {
        return Order::query()->withoutGlobalScopes()->where('person_id', $person);
    }
}
