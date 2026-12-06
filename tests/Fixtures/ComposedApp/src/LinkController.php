<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\ComposedApp\src;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Routes that generate URLs through the composition's URL generator.
 *
 * @internal
 */
final class LinkController extends AbstractController
{
    #[Route('/go', name: 'go', methods: ['GET'])]
    #[Auth(login: false)]
    public function go(): RedirectResponse
    {
        return $this->redirectToRoute('item', ['id' => 7]);
    }

    #[Route('/link', name: 'link', methods: ['GET'])]
    #[Auth(login: false)]
    public function link(): Response
    {
        return new Response($this->generateUrl('item', ['id' => 7], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    #[Route('/items/{id}', name: 'item', methods: ['GET'])]
    #[Auth(login: false)]
    public function item(int $id): Response
    {
        return new Response('item ' . $id);
    }
}
