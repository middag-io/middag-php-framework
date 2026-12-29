<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\PersonalData\App\src;

use Middag\Framework\Privacy\PlaceErasure;

final class DeliveryPlace extends Place
{
    public static function name(): string
    {
        return 'delivery';
    }

    protected function eraseRows(array $rows): PlaceErasure
    {
        return PlaceErasure::nothing()->withKept(Reason::EndsByItself, count($rows));
    }
}
