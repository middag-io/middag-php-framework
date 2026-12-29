<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases;

/** A case that is known not to pass, with the reason. */
final readonly class Known
{
    public function __construct(public Outcome $outcome, public string $reason) {}
}
