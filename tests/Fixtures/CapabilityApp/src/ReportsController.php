<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\CapabilityApp\src;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * An application with a route that requires a capability. Only its modules say
 * who has it.
 *
 * @internal
 */
final class ReportsController
{
    /** The list given to login() grants nothing. */
    #[Route('/login', name: 'login', methods: ['POST'])]
    #[Auth(login: false)]
    #[Csrf(disabled: true)]
    public function login(AuthenticatorInterface $authenticator): Response
    {
        $authenticator->login(7, ['capabilities' => ['reports.view']]);

        return new Response('in');
    }

    #[Route('/reports', name: 'reports', methods: ['GET'])]
    #[Auth(capabilities: ['reports.view'])]
    public function reports(): Response
    {
        return new Response('reports');
    }
}
