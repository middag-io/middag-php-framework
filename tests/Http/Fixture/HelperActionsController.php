<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture;

use Middag\Framework\Http\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Exercises the Symfony-named controller helpers through the kernel.
 *
 * @internal
 */
final class HelperActionsController extends AbstractController
{
    public function missing(): never
    {
        throw $this->createNotFoundException('Task 7 not found');
    }

    public function toRoute(): RedirectResponse
    {
        return $this->redirectToRoute('tasks.show', ['id' => 5]);
    }

    public function toRouteSeeOther(): RedirectResponse
    {
        return $this->redirectToRoute('tasks.show', ['id' => 5], Response::HTTP_SEE_OTHER);
    }

    public function toUnknownRoute(): RedirectResponse
    {
        return $this->redirectToRoute('tasks.unknown');
    }

    public function url(): JsonResponse
    {
        return new JsonResponse([
            'path' => $this->generateUrl('tasks.show', ['id' => 5]),
            'absolute' => $this->generateUrl('tasks.show', ['id' => 5], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
    }

    public function state(): JsonResponse
    {
        return new JsonResponse([
            'params' => $this->params,
            'payload' => $this->payload,
            'inertia' => $this->isInertiaRequest(),
        ]);
    }
}
