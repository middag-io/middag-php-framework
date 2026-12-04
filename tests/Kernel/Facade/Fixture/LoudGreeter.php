<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Facade\Fixture;

/**
 * @internal
 */
final readonly class LoudGreeter implements GreeterInterface
{
    public function __construct(
        private GreeterInterface $inner,
    ) {}

    public function greet(): string
    {
        return strtoupper($this->inner->greet());
    }
}
