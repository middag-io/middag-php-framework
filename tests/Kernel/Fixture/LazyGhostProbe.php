<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Fixture;

/**
 * Lazy service of the dumped-container ghost tests, kept apart from
 * {@see LazyProbe} so no other test has generated a ghost of it first.
 */
class LazyGhostProbe implements PingProbe
{
    public static int $built = 0;

    public string $value = 'pong';

    public function __construct()
    {
        ++self::$built;
    }

    public function ping(): string
    {
        return $this->value;
    }
}
