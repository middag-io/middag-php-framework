<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Privacy\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Middag\Framework\Database\Internal\DbalTransactionConnectionAdapter;
use Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Fixtures\PersonalDataApp\Modules\Shop\Order;

/**
 * The table of the example place, on SQLite in memory.
 *
 * @internal
 */
final class ShopTable
{
    public static function create(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new DbalSchemaBuilderAdapter($connection))->createTable(['name' => 'shop_orders', 'columns' => [
            ['name' => 'id', 'type' => 'int', 'notnull' => true, 'sequence' => true],
            ['name' => 'person_id', 'type' => 'int', 'notnull' => true],
            ['name' => 'product', 'type' => 'char', 'length' => 60],
            ['name' => 'address', 'type' => 'char', 'length' => 60],
            ['name' => 'invoice', 'type' => 'char', 'length' => 60],
        ]]);
        Model::setConnection(new DbalTransactionConnectionAdapter($connection));

        return $connection;
    }

    /**
     * @return string the product, which only this order has
     */
    public static function order(int|string $person, ?string $invoice = null): string
    {
        $product = 'product ' . bin2hex(random_bytes(6));
        Order::create(['person_id' => $person, 'product' => $product, 'address' => 'Street 1', 'invoice' => $invoice]);

        return $product;
    }
}
