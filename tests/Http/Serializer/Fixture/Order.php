<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Serializer\Fixture;

use DateTimeImmutable;
use Symfony\Component\Uid\Uuid;

final class Order
{
    /**
     * @param list<Item> $items
     */
    public function __construct(
        public DateTimeImmutable $placedAt,
        public Uuid $reference,
        public array $items = [],
    ) {}
}
