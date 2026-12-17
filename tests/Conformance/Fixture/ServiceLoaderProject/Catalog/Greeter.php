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
 * A discovered class whose only constructor argument is another discovered
 * class, so it resolves only when the loader left the wiring to autowiring.
 *
 * @internal
 */
final readonly class Greeter
{
    public function __construct(private Clock $clock) {}

    public function greet(string $name): string
    {
        return $name . ' at ' . $this->clock->now();
    }
}
