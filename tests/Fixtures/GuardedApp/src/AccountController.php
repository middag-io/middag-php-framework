<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\GuardedApp\src;

use Middag\Framework\Http\Attribute\Auth;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A route that declares #[Auth], for a composition without an authenticator.
 *
 * @internal
 */
final class AccountController
{
    #[Route('/account', name: 'account')]
    #[Auth]
    public function show(): Response
    {
        return new Response('account');
    }
}
