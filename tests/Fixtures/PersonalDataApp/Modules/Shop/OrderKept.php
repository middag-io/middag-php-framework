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

/**
 * Why an order stays after its person is erased.
 *
 * @internal
 */
enum OrderKept: string
{
    case TaxLaw = 'tax_law';
}
