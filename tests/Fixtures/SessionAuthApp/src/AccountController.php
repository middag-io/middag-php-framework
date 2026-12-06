<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\SessionAuthApp\src;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The routes of an application composed with `SessionAuthenticator::class`.
 *
 * @internal
 */
final class AccountController
{
    #[Route('/', name: 'home', methods: ['GET'])]
    #[Auth(login: false)]
    public function home(): Response
    {
        return new Response('home');
    }

    #[Route('/login', name: 'login', methods: ['POST'])]
    #[Auth(login: false)]
    public function login(AuthenticatorInterface $authenticator, SessionInterface $session): JsonResponse
    {
        $before = $session->getId();
        $authenticator->login(7, ['name' => 'Ada']);

        return new JsonResponse(['before' => $before, 'after' => $session->getId(), 'id' => $authenticator->id()]);
    }

    /** No #[Auth]: login is required. */
    #[Route('/me', name: 'me', methods: ['GET'])]
    public function me(AuthenticatorInterface $authenticator): JsonResponse
    {
        return new JsonResponse(['id' => $authenticator->id()]);
    }
}
