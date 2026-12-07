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
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs the `$then` of a user-context message, where a test dispatches what it needs.
 *
 * @internal
 */
final class UserContextHandlers
{
    #[AsMessageHandler]
    public function sent(SentMessage $message): void
    {
        if ($message->then instanceof Closure) {
            ($message->then)();
        }
    }

    #[AsMessageHandler]
    public function inline(InlineMessage $message): void
    {
        if ($message->then instanceof Closure) {
            ($message->then)();
        }
    }
}
