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

use Middag\Framework\Exception\MiddagNotFoundException;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Cors;
use Middag\Framework\Http\Controller\AbstractController;
use RuntimeException;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;

/**
 * Controller fixture for the kernel's response finalization: preflight, CORS
 * and cache headers on success and error responses, and Response::prepare().
 *
 * @internal
 */
#[Cors(origins: ['https://app.example'], methods: ['POST', 'PUT'], headers: ['Content-Type', 'X-Requested-With'], credentials: true, exposeHeaders: ['X-Total'], maxAge: 600)]
final class FinalizedResponseController extends AbstractController
{
    /** Times an action ran, to prove a refused #[Cache] stops it before it runs. */
    public static int $runs = 0;

    public function create(): JsonResponse
    {
        return new JsonResponse(['created' => true], Response::HTTP_CREATED);
    }

    public function invalid(): JsonResponse
    {
        throw new MiddagValidationException('Invalid ticket.', ['title' => ['Required.']]);
    }

    public function broken(): JsonResponse
    {
        throw new RuntimeException('boom');
    }

    #[Auth(login: true)]
    public function secret(): JsonResponse
    {
        return new JsonResponse(['area' => 'secret']);
    }

    #[Cors(origins: ['*'])]
    public function open(): JsonResponse
    {
        return new JsonResponse(['area' => 'open']);
    }

    #[Cache(maxage: 3600, public: true, vary: ['Accept-Encoding'], staleWhileRevalidate: 30, noStore: false)]
    public function cached(): Response
    {
        $response = new Response('fresh');
        $response->setMaxAge(60);
        $response->setPrivate();

        return $response;
    }

    #[Cache(maxage: 3600)]
    public function missing(): Response
    {
        throw new MiddagNotFoundException('No ticket.');
    }

    #[Cache(etag: 'ticket.version')]
    public function tagged(): Response
    {
        ++self::$runs;

        return new Response('tagged');
    }

    #[Cache(smaxage: 600, public: true)]
    public function shared(int $id): Response
    {
        return new Response('shared ' . $id);
    }

    public function page(): Response
    {
        $response = new Response('<p>page</p>');
        $response->headers->setCookie(Cookie::create('prefs', 'compact'));

        return $response;
    }
}
