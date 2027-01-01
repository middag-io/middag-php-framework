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
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

/**
 * Takes the address out of the 404 and the 405 of the router, before anybody logs
 * them (priority 66 on `kernel.exception`). Symfony writes the whole address, and
 * the page that the visitor came from, in the text of the exception and in the one
 * before it. An address can hold a token or the data of a person, and a wrong
 * method is enough to get there (`GET` in place of `POST` on `/reset/{token}`).
 *
 * The line still has the method and the id of the request. An exception of an action
 * is not touched.
 *
 * @internal
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 66)]
final class UnmatchedAddressListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        $throwable = $event->getThrowable();
        $request = $event->getRequest();

        if ($request->attributes->has('_controller')) {
            return;
        }

        $text = sprintf('No route found for this %s request', $request->getMethod());

        // The one before says to the renderer that the router threw it.
        if ($throwable instanceof NotFoundHttpException) {
            $event->setThrowable(new NotFoundHttpException($text . '.', new ResourceNotFoundException(), $throwable->getCode(), $throwable->getHeaders()));
        } elseif ($throwable instanceof MethodNotAllowedHttpException) {
            $allowed = array_values(array_filter(array_map(trim(...), explode(',', (string) ($throwable->getHeaders()['Allow'] ?? '')))));
            $event->setThrowable(new MethodNotAllowedHttpException($allowed, sprintf('%s: the address takes %s.', $text, implode(', ', $allowed)), new MethodNotAllowedException($allowed), $throwable->getCode(), $throwable->getHeaders()));
        }
    }
}
