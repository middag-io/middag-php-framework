<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture;

use Middag\Framework\Http\Attribute\Auth;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Three routes that require a capability each.
 *
 * @internal
 */
final class CapabilityRoutesController
{
    #[Route('/view', name: 'view_page')]
    #[Auth(capabilities: ['reports.view'])]
    public function view(): Response
    {
        return new Response('view');
    }

    #[Route('/edit', name: 'edit_page')]
    #[Auth(capabilities: ['reports.edti'])]
    public function edit(): Response
    {
        return new Response('edit');
    }

    #[Route('/discount', name: 'discount_page')]
    #[Auth(capabilities: ['give.50%off%now'])]
    public function discount(): Response
    {
        return new Response('discount');
    }
}
