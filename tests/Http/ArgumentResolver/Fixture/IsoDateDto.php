<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver\Fixture;

use DateTimeImmutable;

/**
 * A DTO date with no declared format: the date input rule reads it.
 */
final class IsoDateDto
{
    public function __construct(
        public DateTimeImmutable $startsAt,
    ) {}
}
