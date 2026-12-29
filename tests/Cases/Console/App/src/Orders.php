<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Console\App\src;

use RuntimeException;

/** The orders of the case, in one file of the application. */
final class Orders
{
    public function count(?string $customer = null): int
    {
        if (getenv('CASE_DOWN') === 'database') {
            throw new RuntimeException('The database does not answer.');
        }

        $orders = $this->all();

        return $customer === null ? array_sum($orders) : $orders[$customer] ?? 0;
    }

    public function erase(string $customer): void
    {
        file_put_contents((string) getenv('CASE_ORDERS'), json_encode([$customer => 0] + $this->all(), JSON_THROW_ON_ERROR));
    }

    /** @return array<string, int> */
    private function all(): array
    {
        return json_decode((string) file_get_contents((string) getenv('CASE_ORDERS')), true, 512, JSON_THROW_ON_ERROR);
    }
}
