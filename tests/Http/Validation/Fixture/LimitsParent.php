<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Validation\Fixture;

abstract class LimitsParent
{
    public function __construct(private readonly string $hidden) {}

    public function hidden(): string
    {
        return $this->hidden;
    }
}
