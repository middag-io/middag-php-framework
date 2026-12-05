<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\PrivateDefaults\src;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Tests\Fixture\PrivateDefaults\src\Dto\Ping;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The routes of the private-by-default composition.
 *
 * @internal
 */
#[AsController]
final class ProbeController extends AbstractController
{
    #[Auth(login: false)]
    public function open(): Response
    {
        return new Response('open');
    }

    public function guarded(): Response
    {
        return new Response('guarded');
    }

    #[Auth(login: false)]
    public function ping(MessageBusInterface $bus): Response
    {
        $bus->dispatch(new Ping('hello'));

        return new Response('sent');
    }

    #[Auth(login: false)]
    public function greet(GreetingInterface $greeting): Response
    {
        return new Response($greeting->greet());
    }

    #[Auth(login: false)]
    public function probe(): JsonResponse
    {
        return new JsonResponse([
            'requestStack' => $this->container()->has(RequestStack::class),
            'greeting' => $this->container()->has(GreetingInterface::class),
            'concrete' => $this->container()->has(Greeting::class),
        ]);
    }
}
