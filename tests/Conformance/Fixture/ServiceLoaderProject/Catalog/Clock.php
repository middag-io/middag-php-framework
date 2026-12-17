<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Fixture\ServiceLoaderProject\Catalog;

/**
 * A discovered class with no dependency of its own.
 *
 * @internal
 */
final class Clock
{
    public function now(): string
    {
        return '2026-12-17T00:00:00+00:00';
    }
}
