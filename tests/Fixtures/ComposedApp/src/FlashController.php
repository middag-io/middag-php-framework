<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\ComposedApp\src;

use Closure;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Session\FlashedErrors;
use Middag\Ui\Form\FormErrors;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Post-redirect-get: one route keeps a flash and errors, the next reads them.
 *
 * @internal
 */
final class FlashController
{
    #[Route('/remember', name: 'remember', methods: ['GET'])]
    #[Auth(login: false)]
    public function remember(SessionInterface $session): RedirectResponse
    {
        if ($session instanceof Session) {
            $session->getFlashBag()->add('success', 'Saved.');
        }

        (new FlashedErrors($session))->flash(new FormErrors(['title' => 'Required.']));

        return new RedirectResponse('/recall');
    }

    #[Route('/recall', name: 'recall', methods: ['GET'])]
    #[Auth(login: false)]
    public function recall(): JsonResponse
    {
        $shared = InertiaManager::getShared();

        return new JsonResponse(['flash' => $shared['flash'] instanceof Closure ? $shared['flash']() : $shared['flash'], 'errors' => $shared['errors'] ?? null]);
    }
}
