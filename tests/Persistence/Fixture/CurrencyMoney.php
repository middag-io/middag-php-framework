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

/**
 * A money value over two columns (`amount` in cents and `currency`).
 *
 * @internal
 */
final readonly class CurrencyMoney
{
    public function __construct(
        public int $amount,
        public string $currency,
    ) {}
}
