<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Session;

use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Inertia\InertiaVersionManager;
use Middag\Ui\Form\FormErrors;
use Middag\Ui\Shared\ValueObject\FlashMessages;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Shares the messages and validation errors left by the previous request's
 * redirect as the Inertia `flash` and `errors` props: the read side of
 * post-redirect-get.
 *
 * It runs on `kernel.request` at priority 120, main request only: after the
 * session listener (128) and before the router (32). The `flash` prop is
 * `FlashBag::all()` as it is, a list of messages per level (two
 * `add('success')` give `{success: ['a', 'b']}`). It is shared as a closure, and
 * only the page that shows the messages calls it: a redirect, an error, a file or a
 * partial reload that does not ask for `flash` leaves them for the next page.
 *
 * `errors` is what {@see FlashedErrors::pull()} returns. The errors do not wait: the
 * next request spends them, whatever it answers. They belong to the form that was just
 * sent, and later they could show in another one. Only a visit from before a new version
 * leaves them, because the browser loads that same page again.
 *
 * It reads the session only when the request carries a session cookie
 * (`hasPreviousSession()`); an anonymous request never starts a session to look
 * for messages and gets empty props. When the host's storage is given and says
 * no host session is open, the flash is neither read nor consumed, and the
 * props are empty as well.
 *
 * @api
 */
final readonly class FlashShareListener
{
    /**
     * @internal only the kernel builds it
     */
    public function __construct(
        private string $errorsKey = FlashedErrors::DEFAULT_KEY,
        private ?HostSessionStorage $hostSession = null,
    ) {}

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 120)]
    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        $hostClosed = $this->hostSession instanceof HostSessionStorage && !$this->hostSession->hostSessionActive();

        if ($hostClosed || !$request->hasPreviousSession()) {
            InertiaManager::share('flash', FlashMessages::fromArray([]));
            InertiaManager::share('errors', new FormErrors());

            return;
        }

        $session = $request->getSession();
        $flash = $session instanceof FlashBagAwareSessionInterface ? $session->getFlashBag() : null;

        InertiaManager::share('flash', $flash instanceof FlashBagInterface ? static fn (): FlashMessages => FlashMessages::fromArray($flash->all()) : FlashMessages::fromArray([]));
        // The page that the person sees comes after this answer, and that one shows them.
        InertiaManager::share('errors', InertiaVersionManager::isOutdated($request) || InertiaVersionManager::isOnlyAhead($request) ? new FormErrors() : (new FlashedErrors($session, $this->errorsKey))->pull());
    }
}
