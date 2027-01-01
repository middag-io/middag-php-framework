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

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Sends a request that came in clear to the same address over https, before the
 * application reads it. Behind a proxy, the scheme is what a trusted proxy says.
 * The standalone composition registers it in production, unless the application
 * says otherwise.
 *
 * @internal
 */
final readonly class HttpsRedirectListener
{
    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || $request->isSecure()) {
            return;
        }

        // 308 keeps the method and the body of a request that writes.
        $event->setResponse(new RedirectResponse(
            'https://' . $request->getHost() . $request->getRequestUri(),
            $request->isMethodSafe() ? Response::HTTP_MOVED_PERMANENTLY : Response::HTTP_PERMANENTLY_REDIRECT,
        ));
    }
}
