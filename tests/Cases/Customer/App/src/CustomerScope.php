<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Customer\App\src;

use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Persistence\Scope\Scope;

/** The one point that filters by the customer of the request. */
final class CustomerScope implements Scope
{
    public static string $customer = '';

    public function apply(ModelQuery $query, Model $model): void
    {
        $query->where('customer', self::$customer);
    }
}
