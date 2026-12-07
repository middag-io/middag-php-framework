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
 * A message the user-context tests route to a transport. Its handler runs
 * `$then` when the message is handled as received.
 */
final readonly class SentMessage
{
    public function __construct(
        public string $name = 'sent',
        public ?Closure $then = null,
    ) {}
}
