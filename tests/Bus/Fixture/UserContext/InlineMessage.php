<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture\UserContext;

use Closure;

/**
 * A message no sender takes: it is handled in this process. Its handler runs
 * `$then`, where a test dispatches what it needs.
 */
final readonly class InlineMessage
{
    public function __construct(
        public ?Closure $then = null,
    ) {}
}
