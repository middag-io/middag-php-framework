<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\UnboundApp\src;

use Middag\Framework\Http\Attribute\Auth;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A route that needs no port.
 *
 * @internal
 */
final class HomeController
{
    #[Route('/', name: 'home', methods: ['GET'])]
    #[Auth(login: false)]
    public function home(): Response
    {
        return new Response('home');
    }
}
