<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\InternalEvents\App\src;

/** The filters that the library has to name. */
final class Filters
{
    /** It forgets the return. */
    public static function bad(int $value): void {}
}
