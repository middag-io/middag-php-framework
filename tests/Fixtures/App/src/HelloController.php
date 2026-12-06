<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\App\src;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Inertia\InertiaFactory;
use Middag\Framework\Http\Inertia\InertiaResponse;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The routes of the example application.
 *
 * @internal
 */
final class HelloController
{
    #[Route('/', name: 'hello', methods: ['GET'])]
    #[Auth(login: false)]
    public function hello(): Response
    {
        return new Response('Hello, world!');
    }

    /** No #[Auth]: with an authenticator it requires login. */
    #[Route('/dashboard', name: 'dashboard', methods: ['GET'])]
    public function dashboard(): Response
    {
        return new Response('dashboard');
    }

    #[Route('/write', name: 'write', methods: ['POST'])]
    #[Auth(login: false)]
    public function write(): Response
    {
        return new Response('written');
    }

    #[Route('/session', name: 'session', methods: ['GET'])]
    #[Auth(login: false)]
    public function session(SessionInterface $session): Response
    {
        $session->set('visited', true);

        return new Response('session');
    }

    #[Route('/scheme', name: 'scheme', methods: ['GET'])]
    #[Auth(login: false)]
    public function scheme(Request $request): JsonResponse
    {
        return new JsonResponse(['secure' => $request->isSecure()]);
    }

    #[Route('/log', name: 'log', methods: ['GET'])]
    #[Auth(login: false)]
    public function log(LoggerInterface $logger): Response
    {
        $logger->warning('login failed for token=abc123', ['password' => 'hunter2', 'token' => 'abc123', 'user' => 'ana']);

        return new Response('logged');
    }

    #[Route('/page', name: 'page', methods: ['GET'])]
    #[Auth(login: false)]
    public function page(Request $request): InertiaResponse
    {
        return InertiaFactory::render('Page', [], $request);
    }

    #[Route('/boom', name: 'boom', methods: ['GET'])]
    #[Auth(login: false)]
    public function boom(): never
    {
        throw new RuntimeException('connect failed: password=hunter2');
    }
}
