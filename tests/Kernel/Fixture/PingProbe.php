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
 * Interface of the lazy proxy case of the dumped-container tests: a lazy
 * service declared by an interface gets a generated proxy class on every PHP
 * version.
 */
interface PingProbe
{
    public function ping(): string;
}
