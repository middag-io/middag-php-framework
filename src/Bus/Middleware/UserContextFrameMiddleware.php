<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Middleware;

use Middag\Framework\Bus\Context\UserContextStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * The lower half of the user context (FW-008, "Who stamps the user context"):
 * right after `dispatch_after_current_bus`, it opens the frame of an envelope
 * that is received or carries a {@see UserContextStamp} while it is actually
 * handled. A dispatch held by `DispatchAfterCurrentBusStamp` is handled after
 * {@see UserContextMiddleware} has returned, so the frame that middleware
 * opened is gone by then; this one wraps the handling itself.
 *
 * @internal
 */
final readonly class UserContextFrameMiddleware implements MiddlewareInterface
{
    public function __construct(
        private UserContextFrame $frame,
    ) {}

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $stamp = $envelope->last(UserContextStamp::class);

        if (!$envelope->last(ReceivedStamp::class) instanceof StampInterface && !$stamp instanceof UserContextStamp) {
            return $stack->next()->handle($envelope, $stack);
        }

        $this->frame->open($stamp?->getUserId());

        try {
            return $stack->next()->handle($envelope, $stack);
        } finally {
            $this->frame->close();
        }
    }
}
