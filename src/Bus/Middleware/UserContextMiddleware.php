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

use Closure;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;

/**
 * Puts the {@see UserContextStamp} on the sending side (FW-008, "Who stamps the
 * user context"). It sits before `dispatch_after_current_bus`, so it reads the
 * context at the moment of the dispatch.
 *
 * 1. A received envelope is never stamped; its stamp, or null, opens a frame.
 * 2. An explicit stamp is kept, `UserContextStamp(null)` included, and opens a frame.
 *    {@see UserContextFrameMiddleware}, right after `dispatch_after_current_bus`,
 *    opens the same frame again where a deferred envelope is actually handled.
 * 3. An envelope no sender takes is not stamped, and the resolver is not called.
 * 4. Inside a frame, a sent envelope gets the frame's context: its user id and,
 *    when somebody acts as that user, who acts and the limit.
 * 5. Otherwise it gets the resolver's two answers; an exception of the resolver
 *    propagates and nothing is sent.
 *
 * The resolver may be given as a closure that returns it, so it is built only
 * when rule 5 asks it: a received envelope never builds it.
 *
 * @internal
 */
final readonly class UserContextMiddleware implements MiddlewareInterface
{
    /**
     * @param Closure(): UserContextResolverInterface|UserContextResolverInterface $resolver
     */
    public function __construct(
        private Closure|UserContextResolverInterface $resolver,
        private SendersLocatorInterface $senders,
        private UserContextFrame $frame,
    ) {}

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $stamp = $envelope->last(UserContextStamp::class);

        if ($envelope->last(ReceivedStamp::class) instanceof StampInterface || $stamp instanceof UserContextStamp) {
            return $this->inFrame($stamp, $envelope, $stack);
        }

        if (!$this->isSent($envelope)) {
            return $stack->next()->handle($envelope, $stack);
        }

        return $stack->next()->handle($envelope->with($this->frame->isOpen() ? $this->frame->current() : $this->asked()), $stack);
    }

    /**
     * The answers of the resolver, both read at the moment of the dispatch.
     */
    private function asked(): UserContextStamp
    {
        $resolver = $this->resolver();

        return new UserContextStamp($resolver->getCurrentUserId(), $resolver->getImpersonation());
    }

    private function resolver(): UserContextResolverInterface
    {
        return $this->resolver instanceof Closure ? ($this->resolver)() : $this->resolver;
    }

    private function inFrame(?UserContextStamp $context, Envelope $envelope, StackInterface $stack): Envelope
    {
        $this->frame->open($context);

        try {
            return $stack->next()->handle($envelope, $stack);
        } finally {
            $this->frame->close();
        }
    }

    /**
     * Whether `send_message` will hand the envelope to a sender: the senders
     * locator answers with `TransportNamesStamp` honoured, as it does there.
     */
    private function isSent(Envelope $envelope): bool
    {
        foreach ($this->senders->getSenders($envelope) as $sender) {
            return true;
        }

        return false;
    }
}
