<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Queue\App\src;

/** A class that exists, does something when it is built, and that nobody declared as work. */
final class NotACommand
{
    public static int $built = 0;

    public function __construct()
    {
        ++self::$built;
    }

    public static function fromPayload(array $payload): self
    {
        return new self();
    }
}
