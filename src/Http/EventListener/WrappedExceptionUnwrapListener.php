<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Throwable;

/**
 * Unwraps a Messenger failure on `kernel.exception` (priority 64), before the
 * error listener converts and logs it.
 *
 * A single command bus wraps every handler exception in a
 * `HandlerFailedException`, which would hide a typed exception behind a 500.
 * The listener flattens the wrapped exceptions (nested buses included), keeps
 * the one with the highest status (a {@see HttpExceptionInterface} reports its
 * own status, anything else counts as 500; the first in handler order wins a
 * tie) and makes it the event's throwable. A handler that throws a
 * `MiddagNotFoundException` then gets the same 404 a controller would.
 *
 * @internal
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 64)]
final class WrappedExceptionUnwrapListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        $throwable = $event->getThrowable();

        if (!$throwable instanceof WrappedExceptionsInterface) {
            return;
        }

        $chosen = null;
        $chosenStatus = 0;

        foreach ($throwable->getWrappedExceptions(null, true) as $wrapped) {
            $status = $wrapped instanceof HttpExceptionInterface ? $wrapped->getStatusCode() : 500;

            // Strictly greater: on a tie the first one in handler order stays.
            if ($status > $chosenStatus) {
                $chosen = $wrapped;
                $chosenStatus = $status;
            }
        }

        if ($chosen instanceof Throwable) {
            $event->setThrowable($chosen);
        }
    }
}
