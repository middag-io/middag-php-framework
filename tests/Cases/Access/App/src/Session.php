<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Access\App\src;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** The screen, the sign-in and the end of the sessions. */
#[Auth(login: false)]
final readonly class Session
{
    public function __construct(private AuthenticatorInterface $authenticator) {}

    #[Route('/screen', methods: ['GET'])]
    public function screen(): Response
    {
        return new Response('a screen', headers: ['Cache-Control' => 'public, max-age=60']);
    }

    #[Route('/sign-in', methods: ['POST'])]
    public function signIn(Request $request): Response
    {
        $this->authenticator->login((string) $request->query->get('sub'));

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Route('/sign-out', methods: ['POST'])]
    public function signOut(): Response
    {
        $this->authenticator->logout();

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    /** It stands for the command of who administers. */
    #[Route('/end-sessions', methods: ['POST'])]
    #[Csrf(disabled: true)]
    public function end(Request $request): Response
    {
        $this->authenticator->endAllSessions((string) $request->query->get('sub'));

        return new Response('', Response::HTTP_NO_CONTENT);
    }
}
